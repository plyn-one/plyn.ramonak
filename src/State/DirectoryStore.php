<?php
declare(strict_types=1);

namespace Ramonak\State;

/** Local experimental adapter. The caller supplies an existing, exclusively controlled private directory. */
final class DirectoryStore implements ObjectStore
{
    private string $root;
    private array $counts = ['gets' => 0, 'puts' => 0, 'read_bytes' => 0, 'written_bytes' => 0];

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || is_link($root) || !is_dir($real) || (fileperms($real) & 0077) !== 0) {
            throw new \RuntimeException('State store must be a private directory');
        }
        $this->root = $real;
    }

    private function path(string $name): string
    {
        if (!preg_match('/^(pack|state)-[a-f0-9]{64}$/D', $name)) throw new \InvalidArgumentException('Invalid object name');
        return $this->root . '/' . $name;
    }

    public function put(string $name, string $bytes): void
    {
        $this->counts['puts']++;
        $this->counts['written_bytes'] += strlen($bytes);
        $path = $this->path($name);
        if (strlen($bytes) > Repository::MAX_OBJECT || !hash_equals(substr($name, strpos($name, '-') + 1), hash('sha256', $bytes))) {
            throw new \RuntimeException('Invalid object bytes');
        }
        $tmp = $this->root . '/.pending-' . bin2hex(random_bytes(16));
        $h = fopen($tmp, 'xb');
        if (!$h) throw new \RuntimeException('Cannot stage object');
        try {
            if (!chmod($tmp, 0600) || fwrite($h, $bytes) !== strlen($bytes) || !fflush($h) || !fsync($h)) {
                throw new \RuntimeException('Incomplete object write');
            }
            fclose($h);
            $h = null;
            // Publish atomically without overwriting an existing name.
            if (!@link($tmp, $path)) {
                clearstatcache(true, $path);
                if (is_link($path) || !is_file($path) || filesize($path) !== strlen($bytes)
                    || !hash_equals(hash('sha256', $bytes), (string) hash_file('sha256', $path))) {
                    throw new \RuntimeException('Immutable object conflict');
                }
            }
        } finally {
            if (is_resource($h)) fclose($h);
            unlink($tmp);
        }
    }

    public function get(string $name): string
    {
        $this->counts['gets']++;
        $path = $this->path($name);
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || filesize($path) > Repository::MAX_OBJECT) {
            throw new \RuntimeException('Missing or oversized object');
        }
        $bytes = file_get_contents($path, false, null, 0, Repository::MAX_OBJECT + 1);
        if ($bytes === false || strlen($bytes) > Repository::MAX_OBJECT) throw new \RuntimeException('Object read failed');
        $this->counts['read_bytes'] += strlen($bytes);
        return $bytes;
    }

    /** Counts logical adapter operations, not provider transactions. */
    public function counters(): array { return $this->counts; }
}
