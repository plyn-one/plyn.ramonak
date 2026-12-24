<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * Disaster recovery, not publication rollback. One repository per installation, one writer under
 * its release lock. The B2 writer has no deleteFiles; Restic must not create locks it cannot remove.
 * Never run external repository maintenance concurrently. Only an administrator configures sources.
 */
final class Backup
{
    private array $settings;
    private string $var;
    private Storage $storage;
    private array $credential;
    private string $password;
    private string $restic;

    public function __construct(private Config $config, private string $base, private ?\Closure $process = null, private ?\Closure $clock = null)
    {
        $this->settings = (array) $config->get('backup', []);
        $this->var = (string) $config->require('var_dir');
        $this->storage = new Storage($this->var, $base);
        $this->restic = (string) ($this->settings['restic'] ?? '/usr/bin/restic');
        $credentialFile = $this->privateFile((string) ($this->settings['credential_file'] ?? ''));
        $this->password = $this->privateFile((string) ($this->settings['password_file'] ?? ''));
        if ($credentialFile === $this->password || !preg_match('~^/[^\r\n\0]+$~D', $this->restic)
            || ($this->process === null && !is_executable($this->restic))) {
            throw new OperationError('backup_unconfigured', 'An executable Restic and separate private credential/password files are required', 409);
        }
        $c = json_decode((string) file_get_contents($credentialFile), true);
        if (!is_array($c) || !preg_match('/^[A-Za-z0-9]{10,100}$/D', (string) ($c['key_id'] ?? ''))
            || !preg_match('~^[A-Za-z0-9+/_=-]{16,256}$~D', (string) ($c['application_key'] ?? ''))
            || !preg_match('/^[a-z0-9][a-z0-9-]{4,61}[a-z0-9]$/D', (string) ($c['bucket'] ?? ''))
            || !preg_match('~^(?:[A-Za-z0-9_-]+/)+$~D', (string) ($c['prefix'] ?? ''))
            || strlen(trim((string) file_get_contents($this->password))) < 32) {
            throw new OperationError('backup_unconfigured', 'A scoped B2 credential and a strong repository password are required', 409);
        }
        $this->credential = $c;
    }

    private function privateFile(string $path): string
    {
        $real = realpath($path);
        if ($real === false || is_link($path) || !is_file($real) || (fileperms($real) & 0077) !== 0
            || filesize($real) > 16384 || !is_readable($real)) {
            throw new OperationError('backup_private_file', 'Credential and password files must be private regular files', 409);
        }
        return $real;
    }

    /** All commands serialize with engine/site releases. No provider credential or output is printed. */
    private function locked(callable $work): array
    {
        $file = $this->base . '/var/release.lock';
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new OperationError('backup_lock', 'Invalid release lock', 409);
        }
        $mask = umask(0077);
        $h = fopen($file, 'c+');
        try {
            if (!$h || !flock($h, LOCK_EX | LOCK_NB)) {
                throw new OperationError('backup_busy', 'Another backup or release is running', 409);
            }
            return $work();
        } finally {
            if (is_resource($h)) fclose($h);
            umask($mask);
        }
    }

    /** No inherited Restic/B2 settings, no command shell, no secrets in argv, no remote output in an error. */
    private function command(array $args, array $env = [], ?string $output = null): string
    {
        if ($this->process !== null) return ($this->process)($args, $env, $output);
        if (!function_exists('proc_open')) throw new OperationError('backup_process', 'proc_open is unavailable', 409);
        $stdout = $output === null ? tmpfile() : fopen($output, 'xb');
        $stderr = tmpfile();
        if (!$stdout || !$stderr) throw new OperationError('backup_process', 'Cannot open private process files', 500);
        try {
            $safeEnv = array_intersect_key(getenv(), array_flip(['HOME', 'PATH', 'LANG', 'LC_ALL', 'SSL_CERT_FILE', 'SSL_CERT_DIR', 'TZ']));
            $p = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stderr], $pipes, null, $env + $safeEnv);
            if (!is_resource($p) || proc_close($p) !== 0) {
                throw new OperationError('backup_command_failed', 'Backup subprocess failed; no provider output is returned', 502);
            }
            if ($output !== null) return '';
            rewind($stdout);
            $result = stream_get_contents($stdout, 8 * 1024 * 1024 + 1);
            if ($result === false || strlen($result) > 8 * 1024 * 1024) {
                throw new OperationError('backup_output', 'Backup metadata exceeded the response bound', 502);
            }
            return $result;
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    private function restic(array $args, ?array $credential = null, bool $repositoryLock = false): string
    {
        // Each installation's key is bound to this exact prefix. Never accept a repository URL from a CLI caller.
        $key = $credential ?? $this->credential;
        return $this->command([$this->restic, ...($repositoryLock ? [] : ['--no-lock']), '--no-cache', '--password-file', $this->password,
            '-r', 'b2:' . $this->credential['bucket'] . ':' . $this->credential['prefix'] . 'restic', ...$args],
            ['B2_ACCOUNT_ID' => $key['key_id'], 'B2_ACCOUNT_KEY' => $key['application_key']]);
    }

    public function init(): array
    {
        return $this->locked(function (): array {
            $this->restic(['init']);
            return ['initialized' => true];
        });
    }

    private function snapshots(): array
    {
        $snapshots = json_decode($this->restic(['snapshots', '--json', '--tag', 'ramonak']), true);
        if (!is_array($snapshots) || !array_is_list($snapshots)) {
            throw new OperationError('backup_metadata', 'Invalid snapshot metadata', 502);
        }
        foreach ($snapshots as $s) {
            if (!is_array($s) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($s['id'] ?? ''))
                || !is_string($s['time'] ?? null) || !is_array($s['paths'] ?? null)) {
                throw new OperationError('backup_metadata', 'Invalid snapshot metadata', 502);
            }
        }
        usort($snapshots, static fn ($a, $b) => strcmp($b['time'], $a['time']));
        return $snapshots;
    }

    public function status(): array
    {
        return $this->locked(function (): array {
            $s = $this->snapshots();
            return ['bucket' => $this->credential['bucket'], 'prefix' => $this->credential['prefix'],
                'snapshots' => count($s), 'latest' => isset($s[0]) ? ['id' => $s[0]['id'], 'time' => $s[0]['time']] : null,
                'retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 3], 'remote_prune_enabled' => false,
                'schedule_enabled' => ($this->settings['schedule'] ?? false) === true, 'local_state' => $this->state()];
        });
    }

    /** Consistent database snapshot, not a byte copy of a running SQLite database or its WAL. */
    private function databases(): array
    {
        $primary = (array) $this->config->require('database');
        $extra = $this->settings['additional_databases'] ?? [];
        if (!is_array($extra)) throw new OperationError('backup_database', 'Invalid auxiliary database settings', 409);
        $all = ['primary' => $primary];
        $dsns = [(string) ($primary['dsn'] ?? '')];
        foreach ($extra as $key => $db) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $key) || $key === 'primary'
                || !is_array($db) || !is_string($db['dsn'] ?? null) || in_array($db['dsn'], $dsns, true)) {
                throw new OperationError('backup_database', 'Invalid or duplicate auxiliary database', 409);
            }
            $all[$key] = $db;
            $dsns[] = $db['dsn'];
        }
        return $all;
    }

    private function database(string $dir, array $db, string $stem): array
    {
        $dsn = (string) ($db['dsn'] ?? '');
        if (str_starts_with($dsn, 'sqlite:')) {
            $source = realpath(substr($dsn, 7));
            if ($source === false || !is_file($source) || !class_exists(\SQLite3::class)) {
                throw new OperationError('backup_database', 'A file-based SQLite database and SQLite3 extension are required', 409);
            }
            $file = $dir . '/' . $stem . '.sqlite';
            $from = new \SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new \SQLite3($file, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            try {
                $from->busyTimeout(10000);
                $to->busyTimeout(10000);
                if (!$from->backup($to) || $to->querySingle('PRAGMA integrity_check') !== 'ok') {
                    throw new OperationError('backup_database', 'SQLite snapshot integrity check failed', 500);
                }
            } finally { $from->close(); $to->close(); }
            return ['driver' => 'sqlite', 'file' => $stem . '.sqlite', 'sha256' => hash_file('sha256', $file)];
        }
        if (!str_starts_with($dsn, 'mysql:')) throw new OperationError('backup_database', 'Unsupported database driver', 409);
        $parts = [];
        foreach (explode(';', substr($dsn, 6)) as $part) {
            if ($part === '') continue;
            $kv = explode('=', $part, 2);
            if (count($kv) !== 2 || !in_array($kv[0], ['host','port','unix_socket','dbname','charset'], true)
                || array_key_exists($kv[0], $parts)) throw new OperationError('backup_database', 'Unsupported MariaDB DSN', 409);
            $parts[$kv[0]] = $kv[1];
        }
        $name = $parts['dbname'] ?? '';
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*$/D', $name)) {
            throw new OperationError('backup_database', 'Invalid MariaDB database name', 409);
        }
        // Single-transaction is consistent only for transactional tables.
        $connection = new Db($dsn, $db['user'] ?? null, $db['password'] ?? null, $db['ssl_ca'] ?? null);
        if ((int) $connection->value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'") !== 0) {
            throw new OperationError('backup_database', 'Nontransactional tables require a different backup method', 409);
        }
        $defaults = $dir . '/.mysql-client.cnf';
        $values = ['user' => (string) ($db['user'] ?? ''), 'password' => (string) ($db['password'] ?? '')];
        foreach (['host', 'port', 'unix_socket'] as $k) if (isset($parts[$k])) $values[$k === 'unix_socket' ? 'socket' : $k] = $parts[$k];
        if (isset($db['ssl_ca'])) $values['ssl-ca'] = (string) $db['ssl_ca'];
        $text = "[client]\n";
        foreach ($values as $k => $v) {
            if (preg_match('/[\r\n\0]/', $v)) throw new OperationError('backup_database', 'Unsupported database client setting', 409);
            $text .= $k . '="' . addcslashes($v, "\\\"") . "\"\n";
        }
        if (file_put_contents($defaults, $text) !== strlen($text) || !chmod($defaults, 0600)) {
            throw new OperationError('backup_database', 'Cannot save private dump configuration', 500);
        }
        $file = $dir . '/' . $stem . '.sql';
        try {
            $dump = (string) ($this->settings['mariadb_dump'] ?? '/usr/bin/mariadb-dump');
            if (!str_starts_with($dump, '/')) throw new OperationError('backup_database', 'Absolute MariaDB dump executable required', 409);
            $this->command([$dump, '--defaults-extra-file=' . $defaults, '--single-transaction', '--skip-lock-tables',
                '--quick', '--hex-blob', '--default-character-set=utf8mb4', '--', $name], [], $file);
        } finally { unlink($defaults); }
        if (!is_file($file) || filesize($file) === 0) throw new OperationError('backup_database', 'Empty MariaDB dump', 500);
        return ['driver' => 'mysql', 'file' => $stem . '.sql', 'sha256' => hash_file('sha256', $file)];
    }

    /** Explicit paths, never a whole home/public/cache/var directory by accident. */
    private function sources(): array
    {
        $sources = $this->settings['sources'] ?? [];
        if (!is_array($sources) || !array_is_list($sources) || !$sources) {
            throw new OperationError('backup_sources', 'Explicit nonempty backup.sources is required', 409);
        }
        $deny = [realpath($this->var) ?: $this->var, realpath((string) $this->config->require('cache_dir')) ?: (string) $this->config->require('cache_dir'),
            $this->password, realpath((string) $this->settings['credential_file']), realpath($this->base . '/releases') ?: $this->base . '/releases'];
        foreach ($this->databases() as $settings) {
            $dsn = (string) ($settings['dsn'] ?? '');
            if (str_starts_with($dsn, 'sqlite:')) {
                $db = realpath(substr($dsn, 7));
                if ($db !== false) array_push($deny, $db, $db . '-wal', $db . '-shm');
            }
        }
        $out = [];
        foreach ($sources as $path) {
            $real = is_string($path) && str_starts_with($path, '/') ? realpath($path) : false;
            if ($real === false || $real === '/' || is_link($path) || (!is_dir($real) && !is_file($real))) {
                throw new OperationError('backup_sources', 'A backup source is absent or invalid', 409);
            }
            foreach ($deny as $excluded) {
                if ($excluded && ($real === $excluded || str_starts_with($real, $excluded . '/') || str_starts_with($excluded, $real . '/'))) {
                    throw new OperationError('backup_sources', 'A source overlaps live database, cache, workspaces, releases or backup credentials', 409);
                }
            }
            $out[] = $real;
        }
        return array_values(array_unique($out));
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function state(): array
    {
        $file = $this->var . '/backup-state.json';
        if (is_link($file)) throw new OperationError('backup_state', 'Invalid backup state file', 409);
        if (!file_exists($file)) return ['last_attempt' => null, 'last_success' => null, 'snapshot' => null, 'last_error' => null];
        $s = is_file($file) && filesize($file) <= 4096 ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($s) || array_diff(['last_attempt','last_success','snapshot','last_error'], array_keys($s))
            || ($s['last_attempt'] !== null && !is_int($s['last_attempt']))
            || ($s['last_success'] !== null && !is_int($s['last_success']))
            || ($s['snapshot'] !== null && !preg_match('/^[a-f0-9]{64}$/D', (string) $s['snapshot']))
            || ($s['last_error'] !== null && !preg_match('/^[a-z][a-z0-9_]{0,80}$/D', (string) $s['last_error']))) {
            throw new OperationError('backup_state', 'Invalid backup state', 409);
        }
        return array_intersect_key($s, array_flip(['last_attempt','last_success','snapshot','last_error']));
    }

    private function saveState(array $s): void
    {
        $tmp = $this->var . '/.backup-state-' . bin2hex(random_bytes(6));
        try {
            $json = json_encode($s, JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp, $json) !== strlen($json) || !chmod($tmp, 0600)
                || !rename($tmp, $this->var . '/backup-state.json')) {
                throw new OperationError('backup_state', 'Cannot save backup state', 500);
            }
        } finally { if (is_file($tmp)) unlink($tmp); }
    }

    /** Called frequently by cron, but does not contact the repository until a backup is due. */
    public function due(): array
    {
        return $this->locked(function (): array {
            if (($this->settings['schedule'] ?? false) !== true) return ['skipped' => 'schedule_disabled'];
            $s = $this->state();
            $now = $this->now();
            if ($s['last_success'] !== null && $s['last_success'] > $now - 86400) return ['skipped' => 'daily_backup_current'];
            if ($s['last_attempt'] !== null && $s['last_attempt'] > $now - 3600) return ['skipped' => 'retry_not_due'];
            return $this->recordedRun($s);
        });
    }

    public function run(): array
    {
        return $this->locked(fn (): array => $this->recordedRun($this->state()));
    }

    private function recordedRun(array $s): array
    {
        $s['last_attempt'] = $this->now();
        $s['last_error'] = 'backup_interrupted';
        $this->saveState($s);
        try {
            $result = $this->perform();
            $s['last_success'] = $this->now();
            $s['snapshot'] = $result['snapshot'];
            $s['last_error'] = null;
            $this->saveState($s);
            return $result;
        } catch (\Throwable $e) {
            $s['last_error'] = $e instanceof OperationError ? $e->error : 'backup_failed';
            $this->saveState($s);
            if ($e instanceof OperationError) throw $e;
            throw new OperationError('backup_failed', 'Backup failed; private diagnostics withheld', 500);
        }
    }

    private function perform(): array
    {
            $sources = $this->sources();
            $workspace = $this->storage->create('work', 'backup:run', 'Consistent database snapshot for encrypted off-host backup');
            $dir = $workspace['path'];
            try {
                $databases = $this->databases();
                $db = $this->database($dir, $databases['primary'], 'database');
                $additional = [];
                foreach ($databases as $key => $settings) {
                    if ($key !== 'primary') $additional[$key] = $this->database($dir, $settings, 'database-' . $key);
                }
                $release = trim((string) @file_get_contents($this->base . '/current/RELEASE'));
                if (!preg_match('/^[a-f0-9]{40}$/D', $release)) throw new OperationError('backup_release', 'Current release is not identified', 409);
                $manifest = ['format' => 1, 'release' => $release, 'created_at' => gmdate(DATE_ATOM),
                    'database' => $db, 'additional_databases' => $additional, 'sources' => $sources];
                $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                if (file_put_contents($dir . '/backup-manifest.json', $json) !== strlen($json)) {
                    throw new OperationError('backup_manifest', 'Cannot write backup manifest', 500);
                }
                $result = $this->restic(['backup', '--json', '--tag', 'ramonak', '--host', 'ramonak',
                    '--', $dir, ...$sources]);
                $id = null;
                foreach (explode("\n", $result) as $line) {
                    $v = json_decode($line, true);
                    if (($v['message_type'] ?? '') === 'summary') $id = $v['snapshot_id'] ?? null;
                }
                if (!is_string($id) || !preg_match('/^[a-f0-9]{8,64}$/D', $id)) throw new OperationError('backup_metadata', 'No confirmed snapshot ID', 502);
                $found = array_values(array_filter($this->snapshots(), fn ($s) => str_starts_with($s['id'], $id)));
                if (count($found) !== 1 || !in_array($dir, $found[0]['paths'], true)) {
                    throw new OperationError('backup_metadata', 'Cannot confirm the saved snapshot', 502);
                }
                return ['saved' => true, 'snapshot' => $found[0]['id'], 'database_driver' => $db['driver'], 'additional_databases' => array_keys($additional), 'sources' => count($sources)];
            } finally {
                // Staging is finished even on failure; it is not an authoritative backup.
                $this->storage->finish($workspace['id']);
            }
    }

    /** Policy groups by stable host rather than the changing database staging path.
     * An independent short-lived key is accepted only for apply, through stdin, not a file or argument.
     * No maintenance proceeds without a recent successful backup and a valid plan protecting the latest two.
     */
    public function maintenance(bool $apply = false, ?array $key = null): array
    {
        return $this->locked(function () use ($apply, $key): array {
            $snapshots = $this->snapshots();
            $s = $this->state();
            $latest = $snapshots[0]['id'] ?? null;
            if (count($snapshots) < 2 || !$latest || $s['snapshot'] !== $latest
                || $s['last_success'] === null || $s['last_success'] < $this->now() - 30 * 3600
                || $s['last_success'] > $this->now() + 300 || $s['last_error'] !== null) {
                throw new OperationError('backup_maintenance_stale', 'Maintenance requires two snapshots and a recent confirmed successful backup', 409);
            }
            $policy = ['forget', '--dry-run', '--json', '--group-by', 'host', '--tag', 'ramonak',
                '--keep-last', '2', '--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '3'];
            $groups = json_decode($this->restic($policy), true);
            $all = array_column($snapshots, 'id');
            $keep = $remove = [];
            if (!is_array($groups) || !array_is_list($groups) || !$groups) {
                throw new OperationError('backup_maintenance_plan', 'Invalid retention plan', 502);
            }
            foreach ($groups as $g) {
                if (($g['host'] ?? null) !== 'ramonak' || !is_array($g['keep'] ?? null)
                    || (!is_array($g['remove'] ?? null) && ($g['remove'] ?? null) !== null)) {
                    throw new OperationError('backup_maintenance_plan', 'Invalid retention group', 502);
                }
                array_push($keep, ...array_column($g['keep'], 'id'));
                array_push($remove, ...array_column($g['remove'] ?? [], 'id'));
            }
            $partition = array_merge($keep, $remove);
            if (count($partition) !== count($all) || count(array_unique($partition)) !== count($all)
                || array_diff($partition, $all) || array_diff(array_slice($all, 0, 2), $keep)) {
                throw new OperationError('backup_maintenance_plan', 'Retention plan does not protect the latest two or match the repository', 409);
            }
            $result = ['mode' => $apply ? 'apply' : 'dry-run', 'snapshots' => count($all), 'keep' => count($keep),
                'eligible' => count($remove), 'removed' => 0, 'repository_verified' => false];
            if (!$apply) return $result;
            // The controller provisions exactly this repository's data prefix, never the corporate key.
            if (!is_array($key) || !preg_match('/^[A-Za-z0-9]{10,100}$/D', (string) ($key['key_id'] ?? ''))
                || !preg_match('~^[A-Za-z0-9+/_=-]{16,256}$~D', (string) ($key['application_key'] ?? ''))
                || ($key['bucket'] ?? null) !== $this->credential['bucket']
                || ($key['prefix'] ?? null) !== $this->credential['prefix'] . 'restic/'
                || ($key['key_id'] ?? null) === $this->credential['key_id']) {
                throw new OperationError('backup_maintenance_key', 'A separate repository-scoped maintenance credential is required', 409);
            }
            $this->restic(['check', '--read-data']);
            if ($remove) {
                // Both the local release lock and Restic's repository lock protect this exact plan.
                $this->restic(['forget', ...$remove], $key, true);
                $this->restic(['prune'], $key, true);
                $this->restic(['check', '--read-data']);
            }
            $remaining = array_column($this->snapshots(), 'id');
            if (count($remaining) !== count($keep) || array_diff($remaining, $keep) || array_diff($keep, $remaining)) {
                throw new OperationError('backup_maintenance_result', 'Post-maintenance snapshot set differs from the checked plan', 502);
            }
            return array_replace($result, ['removed' => count($remove), 'repository_verified' => true]);
        });
    }

    public function verify(): array
    {
        return $this->locked(function (): array {
            $this->restic(['check', '--read-data']);
            return ['repository_verified' => true];
        });
    }

    /** Never write into a live installation. The restored workspace is kept until its owner finishes it. */
    public function restore(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) throw new OperationError('backup_snapshot', 'Use a full snapshot ID from status', 422);
        return $this->locked(function () use ($id): array {
            $matches = array_values(array_filter($this->snapshots(), fn ($s) => $s['id'] === $id));
            if (count($matches) !== 1) throw new OperationError('backup_snapshot', 'Unknown Ramonak snapshot', 404);
            $paths = array_values(array_filter($matches[0]['paths'], static fn ($p) => is_string($p)
                && preg_match('~^/(?:[^/]+/)*workspaces/[a-f0-9]{24}/data$~D', $p) && !in_array('..', explode('/', $p), true)));
            if (count($paths) !== 1) throw new OperationError('backup_manifest', 'Snapshot staging path is ambiguous', 409);
            $workspace = $this->storage->create('work', 'backup:restore', 'Isolated recovery verification of snapshot ' . $id);
            try {
                $this->restic(['restore', $id, '--target', $workspace['path'], '--verify']);
                $dir = $workspace['path'] . $paths[0];
                $manifest = json_decode((string) file_get_contents($dir . '/backup-manifest.json'), true);
                if (($manifest['format'] ?? null) !== 1) throw new OperationError('backup_manifest', 'Unknown manifest format', 500);
                $driver = $this->verifyDatabase($dir, $manifest['database'] ?? [], 'database');
                $extra = $manifest['additional_databases'] ?? [];
                if (!is_array($extra)) throw new OperationError('backup_manifest', 'Invalid auxiliary databases', 500);
                $additional = [];
                foreach ($extra as $key => $db) {
                    if (!is_string($key) || $key === 'primary' || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $key) || !is_array($db)) {
                        throw new OperationError('backup_manifest', 'Invalid auxiliary database metadata', 500);
                    }
                    $auxDriver = $this->verifyDatabase($dir, $db, 'database-' . $key);
                    $additional[$key] = ['driver' => $auxDriver, 'database_verified' => $auxDriver === 'sqlite'];
                }
                return ['restored' => true, 'snapshot' => $id, 'workspace' => $workspace['id'],
                    'path' => $workspace['path'], 'database_driver' => $driver, 'database_verified' => $driver === 'sqlite',
                    'additional_databases' => $additional,
                    'note' => $driver === 'mysql' ? 'Dump checksum verified; import into a separate MariaDB database is still required.' : 'SQLite integrity verified; no live files changed.'];
            } catch (\Throwable $e) {
                $this->storage->finish($workspace['id']);
                throw $e;
            }
        });
    }

    private function verifyDatabase(string $dir, array $db, string $stem): string
    {
        $driver = $db['driver'] ?? '';
        $name = match ($driver) { 'sqlite' => $stem . '.sqlite', 'mysql' => $stem . '.sql', default => '' };
        $path = $dir . '/' . $name;
        if (!$name || ($db['file'] ?? '') !== $name || !is_file($path) || is_link($path)
            || !hash_equals((string) ($db['sha256'] ?? ''), (string) hash_file('sha256', $path))) {
            throw new OperationError('backup_manifest', 'Restored database does not match manifest', 500);
        }
        if ($driver === 'sqlite') {
            $conn = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            try {
                if ($conn->querySingle('PRAGMA integrity_check') !== 'ok') throw new OperationError('backup_database', 'Restored SQLite integrity check failed', 500);
            } finally { $conn->close(); }
        }
        return $driver;
    }

}
