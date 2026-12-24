<?php
declare(strict_types=1);

namespace Ramonak;

use Ramonak\Http\Request;
use Ramonak\Media\Icons;
use Ramonak\Render\Feed;
use Ramonak\Search\Index;

/**
 * A whole installation carried to another host (docs/moving.md): a package of its rows and files, independent of the
 * database it leaves and the one it comes to, and the answers of its addresses, to be compared before and after.
 *
 * The package holds personal data (form entries, sessions, visits), so it stays in a private folder. It holds neither the
 * configuration nor a key: it names the configuration's entries, which are set on the new host by hand.
 */
final class Move
{
    /** What belongs to one host or is made again from the rest: built pages, nonces, how far its access log is read, the search. */
    private const LEFT = ['built_page', 'built_page_dep', 'bridge_nonce', 'stat_reader', 'search_doc', 'search_chunk', 'search_query', 'search_quota'];

    public function __construct(private Kernel $kernel, private string $migrations) {}

    /**
     * @param list<string> $public folders and files of the document root that belong to the sites, such as assets
     * @return array<string,mixed>
     */
    public function export(string $dir, array $public = []): array
    {
        if (!is_dir($dir) || is_link($dir) || (fileperms($dir) & 0077) !== 0 || array_diff(scandir($dir) ?: [], ['.', '..'])) {
            throw new OperationError('move_folder', 'The package needs an empty private folder (storage:create migration <task> <purpose>)', 409);
        }
        $files = [];
        foreach ($this->places($public) as $name => $from) {
            if (!file_exists($from)) {
                throw new OperationError('move_source', "There is no {$name} at {$from}", 409);
            }
            self::copy($from, $dir . '/files/' . $name);
        }
        foreach (is_dir($dir . '/files') ? self::files($dir . '/files') : [] as $path) {
            $files[$path] = hash_file('sha256', $dir . '/files/' . $path);
        }
        mkdir($dir . '/tables', 0700);
        // one transaction, so that the rows of every table are of one moment
        $tables = $this->kernel->db->tx(function () use ($dir): array {
            $tables = [];
            foreach ($this->tables() as $table) {
                $h = fopen($dir . '/tables/' . $table . '.jsonl', 'xb');
                $tables[$table] = $this->digest($table, static function (string $line) use ($h): void {
                    if (fwrite($h, $line . "\n") !== strlen($line) + 1) {
                        throw new OperationError('move_write', 'Cannot write the package', 500);
                    }
                });
                fclose($h);
            }
            return $tables;
        });
        $manifest = ['format' => 1, 'made_at' => gmdate(DATE_ATOM), 'from' => $this->kernel->db->driver, 'migrations' => $this->applied(),
            'public' => array_values($public), 'tables' => $tables, 'files' => $files, 'config' => $this->configured()];
        file_put_contents($dir . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return ['package' => $dir, 'rows' => array_sum(array_column($tables, 'rows')), 'files' => count($files), 'sites' => $this->kernel->sites->keys(),
            'config' => $manifest['config'], 'left_behind' => self::LEFT];
    }

    /**
     * Into an installation of the same release with a migrated and empty database. Nothing of an installation that already
     * holds a site or files is written over; a refusal or a failure leaves it as it was.
     * @return array<string,mixed>
     */
    public function import(string $dir): array
    {
        $manifest = json_decode((string) @file_get_contents($dir . '/manifest.json'), true);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== 1) {
            throw new OperationError('move_package', "No package of a move in {$dir}", 422);
        }
        if ($manifest['migrations'] !== $this->applied()) {
            throw new OperationError('move_release', 'Both installations must run the same release, with its migrations applied', 409);
        }
        $db = $this->kernel->db;
        $tables = $this->tables();
        foreach ($tables as $table) {
            if ((int) $db->value("SELECT COUNT(*) FROM {$table}") !== 0) {
                throw new OperationError('move_not_empty', "The database already holds rows ({$table}): a move goes into an empty one", 409);
            }
        }
        $found = is_dir($dir . '/files') ? self::files($dir . '/files') : [];
        $named = array_keys($manifest['files']);
        sort($named);
        if ($found !== $named || array_diff($tables, array_keys($manifest['tables']))) {
            throw new OperationError('move_package', 'The package does not hold what its manifest names', 422);
        }
        foreach ($manifest['files'] as $path => $sha256) {
            if (!hash_equals($sha256, (string) hash_file('sha256', $dir . '/files/' . $path))) {
                throw new OperationError('move_package', "The package's {$path} came changed", 422);
            }
        }
        $places = $this->places($manifest['public']);
        foreach ($places as $name => $to) {
            if (is_link($to) || is_file($to) || (is_dir($to) && array_diff(scandir($to) ?: [], ['.', '..']))) {
                throw new OperationError('move_not_empty', "There is already something at {$to}", 409);
            }
        }
        $written = [];
        try {
            foreach ($places as $name => $to) {
                if (!file_exists($dir . '/files/' . $name)) {
                    continue; // an empty folder
                }
                if (is_dir($to)) {
                    rmdir($to);
                }
                $written[] = $to;
                self::copy($dir . '/files/' . $name, $to, 0755, 0644);
            }
            $this->rows($dir, $manifest['tables'], $tables);
        } catch (\Throwable $e) {
            foreach ($written as $to) {
                self::remove($to);
            }
            throw $e;
        }
        $indexed = 0;
        do {
            $done = $this->kernel->search->sync(500);
            $indexed += $done['indexed'];
        } while ($done['indexed'] + $done['removed'] > 0);
        return ['rows' => array_sum(array_column($manifest['tables'], 'rows')), 'files' => count($manifest['files']), 'sites' => $this->kernel->sites->keys(),
            'indexed' => $indexed, 'config_missing' => array_values(array_diff($manifest['config'], $this->configured()))];
    }

    /**
     * What every address of a site answers: its routes and redirects, home pages, search, feeds, sitemap, icons, media and an
     * address it does not have. Asked of the engine itself, so it needs neither a domain nor a web server.
     * @return array<string,array<string,mixed>>
     */
    public function answers(Site $site): array
    {
        $db = $this->kernel->db;
        $paths = ['/', '/robots.txt', '/sitemap.xml', '/opensearch.xml', '/no-such-address', ...Icons::PATHS];
        foreach (array_keys($site->languages) as $lang) {
            $paths[] = $site->home((string) $lang);
            $paths[] = Feed::path($site, (string) $lang);
            if (($search = Index::path($site, (string) $lang)) !== null) {
                $paths[] = $search;
                $title = (string) $db->value('SELECT title FROM search_doc WHERE site_id = ? AND lang = ? ORDER BY path', [$site->id, $lang]);
                if (preg_match('/[\p{L}\p{N}]{3,}/u', $title, $word)) {
                    $paths[] = $search . '?q=' . rawurlencode($word[0]);
                }
            }
        }
        array_push($paths, ...array_column($db->all('SELECT path FROM route WHERE site_id = ?', [$site->id]), 'path'));
        $answers = [];
        foreach (array_unique(array_filter($paths)) as $path) {
            [$p, $query] = array_pad(explode('?', $path, 2), 2, '');
            $r = $this->kernel->handle(new Request('GET', $site->primaryDomain(), $p, $query));
            $headers = $r->headers;
            ksort($headers);
            $answers[$path] = ['status' => $r->status, 'headers' => $headers, 'sha256' => hash('sha256', $r->body)];
        }
        $media = rtrim((string) $this->kernel->config->get('media_dir', ''), '/');
        foreach ($db->all('SELECT path FROM media WHERE site_id = ?', [$site->id]) as $row) {
            $file = $media . '/' . preg_replace('~^/?media/~', '', (string) $row['path']);
            $answers[$row['path']] = is_file($file) ? ['status' => 200, 'sha256' => hash_file('sha256', $file)] : ['status' => 404];
        }
        ksort($answers);
        return $answers;
    }

    /** The addresses two sets of answers differ on. @return array<string,array{before:mixed,after:mixed}> */
    public static function differences(array $before, array $after): array
    {
        $out = [];
        foreach (array_keys($before + $after) as $path) {
            if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                $out[$path] = ['before' => $before[$path] ?? null, 'after' => $after[$path] ?? null];
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string,string> each folder or file of the package => where it lies in this installation */
    private function places(array $public): array
    {
        $config = $this->kernel->config;
        $places = ['sites' => rtrim((string) $config->require('sites_dir'), '/')];
        if (($media = rtrim((string) $config->get('media_dir', ''), '/')) !== '') {
            $places['media'] = $media;
        }
        $root = rtrim((string) $config->get('public_dir', dirname((string) $config->require('cache_dir'))), '/');
        foreach ($public as $name) {
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D', $name)
                || in_array($name, ['index.php', basename((string) $config->require('cache_dir'))], true) || $root . '/' . $name === $media) {
                throw new OperationError('move_public', 'Name folders or files at the top of the document root; media, built pages, index.php and .htaccess are not among them', 422);
            }
            $places['public/' . $name] = $root . '/' . $name;
        }
        return $places;
    }

    /** The tables that move, in the order the migrations made them. @return list<string> */
    private function tables(): array
    {
        $tables = [];
        foreach ($this->applied() as $migration) {
            preg_match_all('/^CREATE TABLE (?:IF NOT EXISTS )?(\w+)/m', (string) file_get_contents($this->migrations . '/' . $migration), $m);
            array_push($tables, ...$m[1]);
        }
        return array_values(array_diff($tables, self::LEFT));
    }

    /** @return list<string> */
    private function applied(): array
    {
        return array_column($this->kernel->db->all('SELECT name FROM ramonak_migration ORDER BY name'), 'name');
    }

    /** @return list<string> the names of the configuration's entries, never a value */
    private function configured(): array
    {
        $names = array_map('strval', array_keys($this->kernel->config->all()));
        sort($names);
        return $names;
    }

    /** The rows of a table as lines of JSON, and one digest of them whatever order the database gives them in. */
    private function digest(string $table, ?callable $line = null): array
    {
        $hashes = [];
        $rows = $this->kernel->db->pdo()->query("SELECT * FROM {$table}");
        while (($row = $rows->fetch(\PDO::FETCH_ASSOC)) !== false) {
            ksort($row);
            $json = json_encode(array_map(self::plain(...), $row), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $hashes[] = hash('sha256', $json, true);
            $line === null || $line($json);
        }
        sort($hashes, SORT_STRING);
        return ['rows' => count($hashes), 'sha256' => hash('sha256', implode('', $hashes))];
    }

    /** A value as text, since databases differ in the types they answer with; bytes that are no text in base64. */
    private static function plain(mixed $v): mixed
    {
        return $v === null ? null : (mb_check_encoding((string) $v, 'UTF-8') ? (string) $v : ['base64' => base64_encode((string) $v)]);
    }

    private function rows(string $dir, array $expected, array $tables): void
    {
        $db = $this->kernel->db;
        $mysql = $db->driver === 'mysql';
        // rows name others of their own table and of later ones, so references are checked once all are in
        if ($mysql) {
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            $db->tx(function () use ($db, $mysql, $dir, $expected, $tables): void {
                if (!$mysql) {
                    $db->exec('PRAGMA defer_foreign_keys = ON');
                }
                foreach ($tables as $table) {
                    $statement = null;
                    foreach (new \SplFileObject($dir . '/tables/' . $table . '.jsonl') as $line) {
                        if (trim((string) $line) === '') {
                            continue;
                        }
                        $row = json_decode((string) $line, true, 8, JSON_THROW_ON_ERROR);
                        $statement ??= $db->pdo()->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_map(self::column(...), array_keys($row))) . ') VALUES ('
                            . implode(', ', array_fill(0, count($row), '?')) . ')');
                        $statement->execute(array_map(fn ($v) => is_array($v) ? base64_decode($v['base64'], true) : $v, array_values($row)));
                    }
                    if ($this->digest($table) !== $expected[$table]) {
                        throw new OperationError('move_rows', "The rows of {$table} did not arrive as they left", 500);
                    }
                }
            });
        } finally {
            if ($mysql) {
                $db->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }

    private static function column(string $name): string
    {
        return preg_match('/^\w+$/D', $name) ? $name : throw new OperationError('move_package', 'A table of the package names no column', 422);
    }

    /** @return list<string> the files under a folder, by path */
    private static function files(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $files[] = substr($f->getPathname(), strlen($dir) + 1);
        }
        sort($files);
        return $files;
    }

    private static function copy(string $from, string $to, int $folder = 0700, int $file = 0600): void
    {
        if (is_link($from)) {
            throw new OperationError('move_source', "{$from} is a symbolic link: name what it leads to instead", 409);
        }
        if (is_file($from)) {
            if ((!is_dir(dirname($to)) && !mkdir(dirname($to), $folder, true)) || !copy($from, $to) || !chmod($to, $file)) {
                throw new OperationError('move_write', "Cannot copy {$from}", 500);
            }
            return;
        }
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $name) {
            self::copy($from . '/' . $name, $to . '/' . $name, $folder, $file);
        }
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            self::remove($path . '/' . $name);
        }
        @rmdir($path);
    }
}
