<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * A release of the engine onto an installation, one at a time: bin/ramonak release <commit>.
 *
 * The installation keeps each release in releases/<first 12 of its commit>, the running one linked as current, and its
 * own state in var/. A release is built beside the running one (its code, vendor/, RELEASE), its migrations run, the
 * .htaccess of the document root is written when the release makes it differently (the old one kept in var/), current
 * is switched at once, built pages are removed, and the home of every site that answered 200 before must answer 200 after:
 * else current goes back by itself (a site that did not answer before, such as one whose domain lapsed, holds no release). Only one release or rollback runs at a time (var/release.lock); a second is refused and told who holds it.
 * Every step that changes the installation is logged in var/releases.log, one JSON line each; the last releases are
 * kept (releases_keep, 5 by default), with the running and the previous one always, the others removed.
 */
final class Release
{
    /**
     * @param \Closure(string $commit, string $into): void $fetch       puts the tree of the commit into the folder
     * @param \Closure(string $release, ?string $from): void $vendor    gives the release its vendor/, from the running one when it can
     * @param \Closure(string $release, list<string> $args): int $run   runs bin/ramonak of a release, answering its exit code
     * @param \Closure(): array<string,string> $probe                   the sites whose home does not answer 200, each with its answer
     */
    public function __construct(
        private string $base,
        private string $documentRoot,
        private \Closure $fetch,
        private \Closure $vendor,
        private \Closure $run,
        private \Closure $probe,
        private int $keep = 5,
        private ?string $sitesDir = null,
    ) {}

    /**
     * A site's files (its site.json and templates, from its owner's repository) put in place of the running ones, under the
     * same lock and log as a release of the engine: the new files are copied beside the running ones, switched in, the
     * site's row synced from its site.json and its built pages removed; if a site that answered before does not after,
     * the running files come back by themselves. The files replaced are kept in var/sites/<site>/ (the last ones, as
     * releases), so site:rollback returns to them.
     * @return array<string,mixed>
     */
    public function site(string $key, string $from, string $by): array
    {
        $live = $this->siteDir($key);
        if (!is_file($from . '/site.json') || !is_array(json_decode((string) file_get_contents($from . '/site.json'), true))) {
            throw new OperationError('site_files', "{$from} holds no site.json of a site", 422);
        }
        return $this->locked($by, 'site ' . $key, function () use ($key, $from, $by, $live): array {
            $hash = self::treeHash($from);
            if (is_dir($live) && self::treeHash($live) === $hash) {
                return ['site' => $key, 'files' => $hash, 'unchanged' => true];
            }
            $broken = ($this->probe)();
            $staged = dirname($live) . '/.' . $key . '.new-' . bin2hex(random_bytes(4));
            self::copyTree($from, $staged);
            $kept = $this->keepSite($key, $live);
            rename($staged, $live);
            $this->refreshSite($key);
            $failing = array_diff_key(($this->probe)(), $broken);
            if ($failing && $kept !== null) {
                $this->keepSite($key, $live, '-failed');
                rename($kept, $live);
                $this->refreshSite($key);
                $this->log(['by' => $by, 'site' => $key, 'files' => $hash, 'result' => 'site_returned', 'failing' => $failing]);
                throw new OperationError('site_failing', "The new files of {$key} did not answer on " . self::answers($failing) . ': the running ones came back', 500);
            }
            $this->log(['by' => $by, 'site' => $key, 'files' => $hash, 'kept' => $kept, 'result' => 'site_released']);
            return ['site' => $key, 'files' => $hash, 'kept' => $kept, 'removed' => $this->pruneSite($key)];
        });
    }

    /** Back to the files a site had before its last deploy. @return array<string,mixed> */
    public function siteRollback(string $key, string $by): array
    {
        $live = $this->siteDir($key);
        return $this->locked($by, 'site rollback ' . $key, function () use ($key, $by, $live): array {
            $kept = array_values(array_filter(glob($this->base . '/var/sites/' . $key . '/*', GLOB_ONLYDIR) ?: [], fn ($d) => !str_ends_with($d, '-failed') && !str_ends_with($d, '-rolled-back')));
            if ($kept === []) {
                throw new OperationError('site_no_previous', "There are no earlier files of {$key} to go back to", 409);
            }
            sort($kept);
            $to = end($kept);
            $this->keepSite($key, $live, '-rolled-back');
            rename($to, $live);
            $this->refreshSite($key);
            $failing = ($this->probe)();
            $this->log(['by' => $by, 'site' => $key, 'to' => basename($to), 'result' => 'site_rolled_back', 'failing' => $failing]);
            return ['site' => $key, 'to' => basename($to), 'failing' => $failing];
        });
    }

    private function siteDir(string $key): string
    {
        if ($this->sitesDir === null || !preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $key)) {
            throw new OperationError('site_key', 'A site is named by its key (lower-case letters, digits, hyphens), in the sites_dir of the configuration', 422);
        }
        return rtrim($this->sitesDir, '/') . '/' . $key;
    }

    /** Moves the running files of a site into var/sites/<site>/<time><suffix>; null when it had none. */
    private function keepSite(string $key, string $live, string $suffix = ''): ?string
    {
        if (!is_dir($live)) {
            return null;
        }
        $dir = $this->base . '/var/sites/' . $key;
        @mkdir($dir, 0755, true);
        $to = $dir . '/' . gmdate('Ymd\THis\Z') . $suffix;
        for ($n = 2; file_exists($to); $n++) {
            $to = $dir . '/' . gmdate('Ymd\THis\Z') . '-' . $n . $suffix;
        }
        rename($live, $to);
        return $to;
    }

    /** The site's row from its site.json, then its built pages removed, by the running release. */
    private function refreshSite(string $key): void
    {
        $current = $this->base . '/releases/' . $this->current();
        ($this->run)($current, ['site:sync', $key]);
        ($this->run)($current, ['cache:purge', $key]);
    }

    /** @return list<string> the kept files removed, the last ones staying */
    private function pruneSite(string $key): array
    {
        $kept = glob($this->base . '/var/sites/' . $key . '/*', GLOB_ONLYDIR) ?: [];
        sort($kept);
        $removed = [];
        foreach (array_slice($kept, 0, max(0, count($kept) - $this->keep)) as $dir) {
            self::removeTree($dir);
            $removed[] = basename($dir);
        }
        return $removed;
    }

    /** What a tree of files holds, as one hash: each file's path and contents. */
    private static function treeHash(string $dir): string
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $files[substr($f->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $f->getPathname());
            }
        }
        ksort($files);
        return substr(hash('sha256', (string) json_encode($files)), 0, 16);
    }

    private static function copyTree(string $from, string $to): void
    {
        mkdir($to, 0755, true);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            $target = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
            if ($f->isDir()) {
                @mkdir($target, 0755, true);
            } elseif (!copy($f->getPathname(), $target)) {
                self::removeTree($to);
                throw new OperationError('site_files', 'Could not copy ' . $f->getPathname(), 500);
            }
        }
    }

    /** @return array<string,mixed> */
    public function release(string $commit, string $by): array
    {
        if (!preg_match('/^[0-9a-f]{40}$/', $commit)) {
            throw new OperationError('release_commit', 'A release is a full commit of plyn-one/plyn.ramonak: 40 hexadecimal characters');
        }
        return $this->locked($by, $commit, function () use ($commit, $by): array {
            $name = substr($commit, 0, 12);
            $from = $this->current();
            if ($from === $name) {
                return ['release' => $name, 'unchanged' => true];
            }
            $dir = $this->base . '/releases/' . $name;
            if (!is_dir($dir)) {
                $this->build($commit, $dir, $from === null ? null : $this->base . '/releases/' . $from);
            }
            if (($this->run)($dir, ['migrate']) !== 0) {
                $this->log(['by' => $by, 'from' => $from, 'to' => $name, 'result' => 'migration_failed']);
                throw new OperationError('release_migration', "The migrations of {$name} failed: current stays {$from}", 500);
            }
            // a release is held only to the sites that answer now
            $broken = ($this->probe)();
            $htaccess = $this->writeHtaccess($dir);
            $this->switchTo($name);
            ($this->run)($dir, ['cache:purge']);
            $failing = array_diff_key(($this->probe)(), $broken);
            if ($failing && $from !== null) {
                $this->switchTo($from);
                if ($htaccess !== null) {
                    $this->replace($this->documentRoot . '/.htaccess', (string) file_get_contents($htaccess));
                }
                ($this->run)($this->base . '/releases/' . $from, ['cache:purge']);
                $this->log(['by' => $by, 'from' => $from, 'to' => $name, 'result' => 'returned', 'failing' => $failing]);
                throw new OperationError('release_failing', "{$name} did not answer on " . self::answers($failing) . ": current went back to {$from}", 500);
            }
            $this->log(['by' => $by, 'from' => $from, 'to' => $name, 'commit' => $commit, 'result' => 'released', 'htaccess_saved' => $htaccess, 'not_answering' => $broken]);
            return ['release' => $name, 'from' => $from, 'htaccess_saved' => $htaccess, 'not_answering_before' => $broken, 'removed' => $this->prune($name, $from)];
        });
    }

    /** Back to the release that ran before the current one. @return array<string,mixed> */
    public function rollback(string $by): array
    {
        return $this->locked($by, 'rollback', function () use ($by): array {
            $from = $this->current();
            $to = $this->previous();
            if ($to === null || !is_dir($this->base . '/releases/' . $to)) {
                throw new OperationError('release_no_previous', 'There is no previous release to go back to', 409);
            }
            $this->switchTo($to);
            ($this->run)($this->base . '/releases/' . $to, ['cache:purge']);
            $failing = ($this->probe)();
            $this->log(['by' => $by, 'from' => $from, 'to' => $to, 'result' => 'rolled_back', 'failing' => $failing]);
            return ['release' => $to, 'from' => $from, 'failing' => $failing];
        });
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $h = fopen($this->lockFile(), 'c+');
        $busy = $h !== false && !flock($h, LOCK_EX | LOCK_NB);
        $holder = $busy ? json_decode((string) stream_get_contents($h), true) : null;
        if ($h !== false) {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return ['current' => $this->current(), 'previous' => $this->previous(), 'running' => $holder, 'releases' => $this->releases(),
            'log' => array_slice($this->logLines(), -5)];
    }

    /** @template T @param callable(): T $work @return T */
    private function locked(string $by, string $what, callable $work): mixed
    {
        @mkdir($this->base . '/var', 0755, true);
        $h = fopen($this->lockFile(), 'c+');
        if ($h === false) {
            throw new OperationError('release_lock', 'Cannot open ' . $this->lockFile(), 500);
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            $holder = json_decode((string) stream_get_contents($h), true) ?: [];
            fclose($h);
            throw new OperationError('release_running', sprintf('Another release is running: %s by %s since %s; try again when it ends',
                $holder['what'] ?? '?', $holder['by'] ?? '?', $holder['since'] ?? '?'), 409);
        }
        ftruncate($h, 0);
        fwrite($h, (string) json_encode(['what' => $what, 'by' => $by, 'since' => gmdate('c'), 'pid' => getmypid()]));
        fflush($h);
        try {
            return $work();
        } finally {
            ftruncate($h, 0);
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    private function build(string $commit, string $dir, ?string $from): void
    {
        $tmp = $dir . '.tmp-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0755, true);
        try {
            ($this->fetch)($commit, $tmp);
            if (!is_file($tmp . '/bin/ramonak')) {
                throw new OperationError('release_fetch', "The tree of {$commit} has no bin/ramonak", 500);
            }
            self::removeTree($tmp . '/tests');
            file_put_contents($tmp . '/RELEASE', $commit . "\n");
            ($this->vendor)($tmp, $from);
            rename($tmp, $dir);
        } catch (\Throwable $e) {
            self::removeTree($tmp);
            throw $e;
        }
    }

    /** Writes the document root's .htaccess as the release makes it, when it differs. @return ?string where the old one was kept */
    private function writeHtaccess(string $dir): ?string
    {
        if (($this->run)($dir, ['htaccess']) !== 0 || !is_file($dir . '/public/.htaccess')) {
            throw new OperationError('release_htaccess', "The release could not write its .htaccess: current is unchanged", 500);
        }
        $new = (string) file_get_contents($dir . '/public/.htaccess');
        $file = $this->documentRoot . '/.htaccess';
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        if ($old === $new) {
            return null;
        }
        $saved = null;
        if ($old !== null) {
            $saved = $this->base . '/var/htaccess.' . gmdate('Ymd\THis\Z');
            file_put_contents($saved, $old);
        }
        $this->replace($file, $new);
        return $saved;
    }

    private function replace(string $file, string $text): void
    {
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $text);
        @chmod($tmp, 0644);
        rename($tmp, $file);
    }

    private function switchTo(string $name): void
    {
        $link = $this->base . '/current.new-' . bin2hex(random_bytes(4));
        symlink('releases/' . $name, $link);
        rename($link, $this->base . '/current');
    }

    private function current(): ?string
    {
        $target = @readlink($this->base . '/current');
        return $target === false ? null : basename($target);
    }

    /** The release that ran before the current one, by the log, else the newest other release. */
    private function previous(): ?string
    {
        $current = $this->current();
        foreach (array_reverse($this->logLines()) as $line) {
            if (in_array($line['result'] ?? '', ['released', 'rolled_back'], true) && ($line['to'] ?? null) === $current && !empty($line['from'])) {
                return (string) $line['from'];
            }
        }
        foreach ($this->releases() as $name) {
            if ($name !== $current) {
                return $name;
            }
        }
        return null;
    }

    /** The releases of the installation, the newest first. @return list<string> */
    private function releases(): array
    {
        $dirs = array_filter(glob($this->base . '/releases/*', GLOB_ONLYDIR) ?: [], fn ($d) => preg_match('~/[0-9a-f]{12}$~', $d));
        usort($dirs, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        return array_map('basename', $dirs);
    }

    /** @return list<string> the releases removed */
    private function prune(string $current, ?string $previous): array
    {
        $removed = [];
        foreach (array_slice($this->releases(), $this->keep) as $name) {
            if ($name !== $current && $name !== $previous) {
                self::removeTree($this->base . '/releases/' . $name);
                $removed[] = $name;
            }
        }
        foreach (glob($this->base . '/releases/*.tmp-*', GLOB_ONLYDIR) ?: [] as $stale) {
            if (filemtime($stale) < time() - 3600) {
                self::removeTree($stale);
            }
        }
        return $removed;
    }

    /** @param array<string,string> $failing */
    private static function answers(array $failing): string
    {
        return implode(', ', array_map(fn ($site, $answer) => "{$site} ({$answer})", array_keys($failing), $failing));
    }

    private function lockFile(): string
    {
        return $this->base . '/var/release.lock';
    }

    private function log(array $entry): void
    {
        file_put_contents($this->base . '/var/releases.log', json_encode(['at' => gmdate('c')] + $entry, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<array<string,mixed>> */
    private function logLines(): array
    {
        $file = $this->base . '/var/releases.log';
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        return array_values(array_filter(array_map(fn ($l) => json_decode($l, true), $lines ?: []), 'is_array'));
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($path);
    }
}
