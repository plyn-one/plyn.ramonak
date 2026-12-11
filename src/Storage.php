<?php
declare(strict_types=1);

namespace Ramonak;

/** Private workspaces: only registered, explicitly finished work expires. No arbitrary deletion paths. */
final class Storage
{
    private const RETENTION = ['work' => 86400, 'backup' => 604800, 'migration' => 604800];
    private string $root;

    public function __construct(string $varDir, private string $base, private ?\Closure $clock = null)
    {
        $this->root = rtrim($varDir, '/') . '/workspaces';
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /** The returned data/ directory is private and is the only place for workspace files. */
    public function create(string $kind, string $task, string $purpose): array
    {
        if (!isset(self::RETENTION[$kind]) || trim($task) === '' || trim($purpose) === ''
            || strlen($task) > 256 || strlen($purpose) > 1024) {
            throw new OperationError('storage_input', 'Choose work, backup or migration, a task reference and a purpose', 422);
        }
        return $this->locked(function () use ($kind, $task, $purpose): array {
            $id = bin2hex(random_bytes(12));
            $dir = $this->root . '/' . $id;
            if (!mkdir($dir, 0700) || !mkdir($dir . '/data', 0700)) {
                throw new OperationError('storage_write', 'Cannot create private workspace', 500);
            }
            $meta = ['id' => $id, 'kind' => $kind, 'task' => $task, 'purpose' => $purpose,
                'created_at' => $this->now(), 'finished_at' => null, 'expires_at' => null];
            $this->write($dir, $meta);
            return $meta + ['path' => $dir . '/data'];
        });
    }

    /** Finish only when no worker still needs the files. Repeated finish does not extend expiry. */
    public function finish(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{24}$/D', $id)) {
            throw new OperationError('storage_input', 'Invalid workspace identifier', 422);
        }
        return $this->locked(function () use ($id): array {
            $dir = $this->root . '/' . $id;
            $meta = $this->metadata($dir);
            if ($meta === null) {
                throw new OperationError('storage_unknown', 'Not a valid managed workspace', 404);
            }
            if ($meta['finished_at'] === null) {
                $meta['finished_at'] = max($this->now(), $meta['created_at']);
                $meta['expires_at'] = $meta['finished_at'] + self::RETENTION[$meta['kind']];
                $this->write($dir, $meta);
            }
            return $meta;
        });
    }

    /** Logical file bytes; symlinks are not followed. Old backups are visible but unclassified. */
    public function status(): array
    {
        return $this->locked(function (): array {
            $report = $this->inventory();
            foreach ($this->children($this->base . '/backups') as $path) {
                $report['unclassified'][] = ['path' => $path, 'bytes' => $this->bytes($path),
                    'reason' => 'legacy backup; classify manually'];
            }
            return $report;
        });
    }

    public function prune(bool $dryRun = true): array
    {
        return $this->locked(function () use ($dryRun): array {
            $report = $this->inventory();
            $eligible = [];
            $removed = [];
            foreach ($report['workspaces'] as $entry) {
                if ($entry['state'] !== 'expired') {
                    continue;
                }
                $eligible[] = ['id' => $entry['id'], 'bytes' => $entry['bytes'], 'expires_at' => $entry['expires_at']];
                if (!$dryRun) {
                    $dir = $this->root . '/' . $entry['id'];
                    $meta = $this->metadata($dir);
                    if ($meta === null || $meta['expires_at'] === null || $meta['expires_at'] > $this->now()) {
                        throw new OperationError('storage_changed', 'Workspace changed during cleanup', 409);
                    }
                    $this->removeTree($dir . '/data');
                    if (!unlink($dir . '/workspace.json') || !rmdir($dir)) {
                        throw new OperationError('storage_remove', 'Cannot finish workspace removal', 500);
                    }
                    $removed[] = $entry['id'];
                }
            }
            return ['dry_run' => $dryRun, 'eligible' => $eligible, 'removed' => $removed,
                'eligible_bytes' => array_sum(array_column($eligible, 'bytes'))];
        });
    }

    private function inventory(): array
    {
        $entries = [];
        $unknown = [];
        foreach ($this->children($this->root) as $dir) {
            if (basename($dir) === '.lock') {
                continue;
            }
            $meta = $this->metadata($dir);
            if ($meta === null) {
                $unknown[] = ['path' => $dir, 'bytes' => $this->bytes($dir), 'reason' => 'unrecognized workspace; retained'];
                continue;
            }
            $entries[] = $meta + ['path' => $dir . '/data', 'bytes' => $this->bytes($dir . '/data'),
                'state' => $meta['finished_at'] === null ? 'active' : ($meta['expires_at'] <= $this->now() ? 'expired' : 'retained'),
                'needs_review' => $meta['finished_at'] === null && $meta['created_at'] <= $this->now() - self::RETENTION[$meta['kind']]];
        }
        return ['policy_seconds' => self::RETENTION, 'workspaces' => $entries, 'unclassified' => $unknown,
            'managed_bytes' => array_sum(array_column($entries, 'bytes'))];
    }

    private function metadata(string $dir): ?array
    {
        clearstatcache();
        if (!preg_match('/^[a-f0-9]{24}$/D', basename($dir)) || is_link($dir) || !is_dir($dir)) {
            return null;
        }
        $file = $dir . '/workspace.json';
        $data = $dir . '/data';
        if (is_link($file) || !is_file($file) || is_link($data) || !is_dir($data)
            || filesize($file) > 8192 || array_diff(array_map('basename', $this->children($dir)), ['workspace.json', 'data'])) {
            return null;
        }
        $m = json_decode((string) file_get_contents($file), true);
        if (!is_array($m) || ($m['id'] ?? null) !== basename($dir) || !is_string($m['kind'] ?? null)
            || !isset(self::RETENTION[$m['kind']]) || !is_string($m['task'] ?? null) || trim($m['task']) === ''
            || !is_string($m['purpose'] ?? null) || trim($m['purpose']) === '' || !is_int($m['created_at'] ?? null)
            || !array_key_exists('finished_at', $m) || !array_key_exists('expires_at', $m)) {
            return null;
        }
        if ($m['finished_at'] === null && $m['expires_at'] === null) {
            return $m;
        }
        return is_int($m['finished_at']) && $m['finished_at'] >= $m['created_at']
            && $m['expires_at'] === $m['finished_at'] + self::RETENTION[$m['kind']] ? $m : null;
    }

    private function write(string $dir, array $meta): void
    {
        $tmp = $dir . '/.manifest-' . bin2hex(random_bytes(6));
        try {
            $json = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (file_put_contents($tmp, $json) !== strlen($json) || !chmod($tmp, 0600) || !rename($tmp, $dir . '/workspace.json')) {
                throw new OperationError('storage_write', 'Cannot save workspace metadata', 500);
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /** @return list<string> */
    private function children(string $dir): array
    {
        if (is_link($dir) || !is_dir($dir)) {
            return [];
        }
        $names = scandir($dir);
        if ($names === false) {
            throw new OperationError('storage_read', 'Cannot read workspace directory', 500);
        }
        return array_map(fn ($name) => $dir . '/' . $name, array_values(array_diff($names, ['.', '..'])));
    }

    private function bytes(string $path): int
    {
        if (is_link($path)) {
            return 0;
        }
        if (is_file($path)) {
            return (int) filesize($path);
        }
        return array_sum(array_map(fn ($p) => $this->bytes($p), $this->children($path)));
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            if (!unlink($path)) {
                throw new OperationError('storage_remove', 'Cannot remove workspace entry', 500);
            }
            return;
        }
        foreach ($this->children($path) as $child) {
            $this->removeTree($child);
        }
        if (!rmdir($path)) {
            throw new OperationError('storage_remove', 'Cannot remove workspace directory', 500);
        }
    }

    private function locked(callable $work): mixed
    {
        clearstatcache();
        if (is_link($this->root)) {
            throw new OperationError('storage_path', 'Workspace root must not be a symbolic link', 409);
        }
        if (!is_dir($this->root) && !@mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new OperationError('storage_write', 'Cannot create workspace root', 500);
        }
        if (is_link($this->root) || (fileperms($this->root) & 0077) !== 0) {
            throw new OperationError('storage_path', 'Workspace root must be private', 409);
        }
        $file = $this->root . '/.lock';
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new OperationError('storage_path', 'Workspace lock must be a regular file', 409);
        }
        $h = fopen($file, 'c+');
        if ($h === false) {
            throw new OperationError('storage_lock', 'Cannot open workspace lock', 500);
        }
        try {
            if (!flock($h, LOCK_EX | LOCK_NB)) {
                throw new OperationError('storage_busy', 'Another workspace operation is running', 409);
            }
            return $work();
        } finally {
            fclose($h);
        }
    }
}
