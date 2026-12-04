<?php
declare(strict_types=1);

namespace Ramonak\Render;

use Ramonak\Db;

/**
 * Built pages: the HTML of a published page written as a file the web server sends without PHP
 * (public/_cache/<host><path>/index.html, see public/.htaccess). A file is removed when anything it was made from changes;
 * the next request builds it again. Writes are atomic: a reader sees the old file or the new, never a part.
 *
 * A removal is never undone by a render that began before it. Every removal moves the generation of the cache on
 * (.generation in its root, under an exclusive lock); a request reads the generation before it renders and store()
 * publishes its file only while the generation is still the one it read. A removal made inside a transaction (an
 * operation that changes content) is made again, with the generation moved on, once the transaction commits: a render
 * that read the content before the commit cannot leave its page behind either. Building a page is only a saving: when
 * the database refuses to record it (two requests building one page at once), the page is simply not built this time.
 */
final class PageCache
{
    public function __construct(private Db $db, private string $root) {}

    public function file(string $host, string $path): string
    {
        return $this->root . '/' . $host . ($path === '/' ? '' : $path) . '/index.html';
    }

    /** The generation of the cache, read before a page is rendered and given to store(). */
    public function generation(): int
    {
        return $this->locked(LOCK_SH, fn ($h): int => self::read($h));
    }

    /** Publishes a rendered page, unless anything was removed since $since. @param list<string> $deps @return bool stored */
    public function store(int $siteId, string $host, string $path, string $html, array $deps, int $since): bool
    {
        $file = $this->file($host, $path);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $dir . '/.index.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $html) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        try {
            $this->db->tx(function () use ($siteId, $host, $path, $file, $deps): void {
                $this->db->exec('DELETE FROM built_page_dep WHERE host = ? AND path = ?', [$host, $path]);
                $this->db->exec('DELETE FROM built_page WHERE host = ? AND path = ?', [$host, $path]);
                $this->db->exec('INSERT INTO built_page (site_id, host, path, file, built_at) VALUES (?, ?, ?, ?, ?)', [$siteId, $host, $path, $file, $this->db->now()]);
                foreach (array_unique($deps) as $dep) {
                    $this->db->exec('INSERT INTO built_page_dep (host, path, dep) VALUES (?, ?, ?)', [$host, $path, $dep]);
                }
            });
        } catch (\PDOException) {
            // a deadlock or a lost race with another request building the same page: it is built the next time
            @unlink($tmp);
            return false;
        }
        $stored = $this->locked(LOCK_EX, function ($h) use ($since, $tmp, $file): bool {
            return self::read($h) === $since && rename($tmp, $file);
        });
        if (!$stored) {
            // something it was made from changed while it was rendered: no file, and no record of one
            @unlink($tmp);
            $this->remove(['host' => $host, 'path' => $path, 'file' => $file]);
        }
        return $stored;
    }

    /** Removes every built page made from any of these sources. @param list<string> $deps @return int pages removed */
    public function invalidate(array $deps): int
    {
        if (!$deps) {
            return 0;
        }
        return $this->removing(function () use ($deps): array {
            $marks = implode(',', array_fill(0, count($deps), '?'));
            return $this->db->all("SELECT DISTINCT b.host, b.path, b.file FROM built_page_dep d JOIN built_page b ON b.host = d.host AND b.path = d.path
                WHERE d.dep IN ({$marks})", array_values($deps));
        });
    }

    public function purgeSite(int $siteId): int
    {
        return $this->removing(fn (): array => $this->db->all('SELECT host, path, file FROM built_page WHERE site_id = ?', [$siteId]));
    }

    public function purgePath(string $host, string $path): void
    {
        $this->removing(fn (): array => [['host' => $host, 'path' => $path, 'file' => $this->file($host, $path)]]);
    }

    /**
     * Moves the generation on and removes the pages $pages() finds; inside a transaction, again once it commits.
     * @param callable(): list<array{host:string, path:string, file:string}> $pages
     */
    private function removing(callable $pages): int
    {
        $this->bump();
        $found = $pages();
        foreach ($found as $p) {
            $this->remove($p);
        }
        if ($this->db->inTransaction()) {
            $this->db->afterCommit(function () use ($pages): void {
                $this->bump();
                foreach ($pages() as $p) {
                    $this->remove($p);
                }
            });
        }
        return count($found);
    }

    private function bump(): void
    {
        $this->locked(LOCK_EX, function ($h): void {
            $next = self::read($h) + 1;
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) $next);
            fflush($h);
        });
    }

    /** Runs $work with the generation file open and locked. @template T @param callable(resource): T $work @return T */
    private function locked(int $mode, callable $work): mixed
    {
        if (!is_dir($this->root)) {
            @mkdir($this->root, 0755, true);
        }
        $h = fopen($this->root . '/.generation', 'c+');
        if ($h === false) {
            throw new \RuntimeException('PageCache: cannot open ' . $this->root . '/.generation');
        }
        try {
            flock($h, $mode);
            return $work($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** @param resource $h */
    private static function read($h): int
    {
        rewind($h);
        return (int) stream_get_contents($h);
    }

    /** @param array{host:string, path:string, file:string} $page */
    private function remove(array $page): void
    {
        @unlink((string) $page['file']);
        $this->db->exec('DELETE FROM built_page_dep WHERE host = ? AND path = ?', [$page['host'], $page['path']]);
        $this->db->exec('DELETE FROM built_page WHERE host = ? AND path = ?', [$page['host'], $page['path']]);
    }
}
