<?php
declare(strict_types=1);

namespace Ramonak\State;

/**
 * Experimental bounded state format. Pure bytes in/out: database capture and filesystem
 * publication belong to a separate layer. The previous authenticated manifest is the
 * deduplication index. No local metadata is necessary to restore a named state.
 */
final class Repository
{
    public const BLOCK = 262144;
    public const PACK = 4194304;
    public const MAX_STATE = 67108864;
    public const MAX_OBJECT = 8388608 + 28;
    private const MAX_ENTRIES = 4096;
    private const MAX_REFS = 8192;
    private const FORMAT = 'ramonak-state/experiment-1';
    private string $packKey;
    private string $stateKey;
    private string $idKey;

    public function __construct(private ObjectStore $store, string $key)
    {
        if (strlen($key) !== 32 || !function_exists('openssl_encrypt') || !function_exists('gzcompress')) {
            throw new \InvalidArgumentException('Experimental state requires a random 32-byte key, OpenSSL and zlib');
        }
        // Independent keys for distinct uses. One random master key per repository.
        $this->packKey = hash_hkdf('sha256', $key, 32, self::FORMAT . '/pack');
        $this->stateKey = hash_hkdf('sha256', $key, 32, self::FORMAT . '/state');
        $this->idKey = hash_hkdf('sha256', $key, 32, self::FORMAT . '/block-id');
    }

    private function id(string $bytes): string { return hash_hmac('sha256', $bytes, $this->idKey); }
    private static function validId(mixed $id): bool { return is_string($id) && preg_match('/^[a-f0-9]{64}$/D', $id) === 1; }

    private function encode(string $kind, string $data): string
    {
        $key = $kind === 'pack' ? $this->packKey : $this->stateKey;
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, self::FORMAT . '/' . $kind, 16);
        if ($cipher === false || strlen($tag) !== 16) throw new \RuntimeException('Encryption failed');
        return $nonce . $tag . $cipher;
    }

    private function write(string $kind, string $data): string
    {
        $bytes = $this->encode($kind, $data);
        if (strlen($bytes) > self::MAX_OBJECT) throw new \RuntimeException('Object too large');
        $id = hash('sha256', $bytes);
        $this->store->put($kind . '-' . $id, $bytes);
        return $id;
    }

    private function read(string $kind, string $id): string
    {
        if (!self::validId($id)) throw new \RuntimeException('Invalid object identity');
        $bytes = $this->store->get($kind . '-' . $id);
        if (strlen($bytes) < 28 || strlen($bytes) > self::MAX_OBJECT || !hash_equals($id, hash('sha256', $bytes))) {
            throw new \RuntimeException('Object identity mismatch');
        }
        $key = $kind === 'pack' ? $this->packKey : $this->stateKey;
        $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12),
            substr($bytes, 12, 16), self::FORMAT . '/' . $kind);
        if ($plain === false) throw new \RuntimeException('Object authentication failed');
        return $plain;
    }

    private static function name(mixed $name): bool
    {
        // Logical portable names, not filesystem paths. Reject absolute paths, traversal,
        // backslashes, controls, empty segments and ambiguous numeric-only PHP array keys.
        if (!is_string($name) || strlen($name) > 512 || !preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', $name)) return false;
        foreach (explode('/', $name) as $p) if ($p === '.' || $p === '..') return false;
        return true;
    }

    private function manifest(string $id): array
    {
        $m = json_decode($this->read('state', $id), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($m) || ($m['format'] ?? null) !== self::FORMAT || !is_array($m['entries'] ?? null)
            || !is_array($m['blocks'] ?? null) || count($m['entries']) > self::MAX_ENTRIES
            || count($m['blocks']) > self::MAX_REFS || !array_key_exists('parent', $m)
            || ($m['parent'] !== null && !self::validId($m['parent']))) throw new \RuntimeException('Invalid manifest');
        $used = [];
        $total = $refs = 0;
        foreach ($m['entries'] as $name => $entry) {
            if (!self::name($name) || !is_array($entry) || !is_int($entry['size'] ?? null)
                || $entry['size'] < 0 || $entry['size'] > self::MAX_STATE
                || !self::validId($entry['digest'] ?? null) || !is_array($entry['blocks'] ?? null)
                || !array_is_list($entry['blocks'])) throw new \RuntimeException('Invalid entry');
            $total += $entry['size'];
            $refs += count($entry['blocks']);
            if ($total > self::MAX_STATE || $refs > self::MAX_REFS) throw new \RuntimeException('State exceeds bounds');
            $length = 0;
            foreach ($entry['blocks'] as $i => $block) {
                if (!self::validId($block)) throw new \RuntimeException('Invalid block identity');
                $r = $m['blocks'][$block] ?? null;
                if (!is_array($r) || !self::validId($r['pack'] ?? null)
                    || !is_int($r['offset'] ?? null) || !is_int($r['size'] ?? null)
                    || $r['offset'] < 0 || $r['offset'] >= self::PACK || $r['size'] < 1 || $r['size'] > self::BLOCK
                    || $r['size'] > self::PACK - $r['offset']
                    || ($i < count($entry['blocks']) - 1 && $r['size'] !== self::BLOCK)) throw new \RuntimeException('Invalid block location');
                $used[$block] = true;
                $length += $r['size'];
            }
            if ($length !== $entry['size']) throw new \RuntimeException('Entry size mismatch');
        }
        if (count($used) !== count($m['blocks'])) throw new \RuntimeException('Unreferenced block in manifest');
        return $m;
    }

    /** Save a coherent, explicitly supplied mapping of logical names to bytes. A parent is optional. */
    public function save(array $entries, ?string $parent = null): array
    {
        if (count($entries) > self::MAX_ENTRIES) throw new \InvalidArgumentException('Too many entries');
        $total = $refs = 0;
        foreach ($entries as $name => $bytes) {
            if (!self::name($name) || !is_string($bytes)) throw new \InvalidArgumentException('Invalid logical entry');
            $total += strlen($bytes);
            $refs += (int) ceil(strlen($bytes) / self::BLOCK);
            if ($total > self::MAX_STATE || $refs > self::MAX_REFS) throw new \InvalidArgumentException('State exceeds bounds');
        }
        ksort($entries, SORT_STRING);
        $previous = $parent === null ? ['entries' => [], 'blocks' => []] : $this->manifest($parent);
        $manifest = ['format' => self::FORMAT, 'parent' => $parent, 'entries' => [], 'blocks' => []];
        $pending = [];
        $pack = '';
        $new = $reused = $packs = $newBytes = 0;
        $flush = function () use (&$pack, &$pending, &$manifest, &$packs): void {
            if ($pack === '') return;
            $compressed = gzcompress($pack, 3);
            if ($compressed === false) throw new \RuntimeException('Pack compression failed');
            $id = $this->write('pack', $compressed);
            foreach ($pending as $block => $location) $manifest['blocks'][$block] = ['pack' => $id] + $location;
            $pack = '';
            $pending = [];
            $packs++;
        };
        foreach ($entries as $name => $bytes) {
            $blocks = [];
            for ($offset = 0, $n = strlen($bytes); $offset < $n; $offset += self::BLOCK) {
                $part = substr($bytes, $offset, self::BLOCK);
                $block = $this->id($part);
                $blocks[] = $block;
                if (isset($manifest['blocks'][$block]) || isset($pending[$block])) { $reused++; continue; }
                if (isset($previous['blocks'][$block])) {
                    $manifest['blocks'][$block] = $previous['blocks'][$block];
                    $reused++;
                    continue;
                }
                if (strlen($pack) + strlen($part) > self::PACK) $flush();
                $pending[$block] = ['offset' => strlen($pack), 'size' => strlen($part)];
                $pack .= $part;
                $new++;
                $newBytes += strlen($part);
            }
            $manifest['entries'][$name] = ['size' => strlen($bytes), 'digest' => $this->id($bytes), 'blocks' => $blocks];
        }
        // Identical state is already committed: no new manifest or data is needed.
        if ($parent !== null && $manifest['entries'] === $previous['entries']) {
            return ['state' => $parent, 'unchanged' => true, 'logical_bytes' => $total, 'new_blocks' => 0,
                'reused_blocks' => $reused, 'new_packs' => 0, 'new_block_bytes' => 0];
        }
        $flush();
        // Commit last. A failed/interrupted pack upload cannot publish a manifest.
        $id = $this->write('state', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return ['state' => $id, 'unchanged' => false, 'logical_bytes' => $total, 'new_blocks' => $new,
            'reused_blocks' => $reused, 'new_packs' => $packs, 'new_block_bytes' => $newBytes];
    }

    /** No parent traversal, local index, original host, or filesystem writes. Read each used pack once. */
    public function restore(string $state): array
    {
        $m = $this->manifest($state);
        $groups = [];
        foreach ($m['blocks'] as $block => $location) $groups[$location['pack']][$block] = $location;
        $parts = [];
        foreach ($groups as $pack => $locations) {
            $compressed = $this->read('pack', $pack);
            $data = @gzuncompress($compressed, self::PACK);
            if ($data === false) throw new \RuntimeException('Invalid compressed pack');
            foreach ($locations as $block => $r) {
                $part = substr($data, $r['offset'], $r['size']);
                if (strlen($part) !== $r['size'] || !hash_equals($block, $this->id($part))) {
                    throw new \RuntimeException('Block integrity mismatch');
                }
                $parts[$block] = $part;
            }
        }
        $result = [];
        foreach ($m['entries'] as $name => $entry) {
            $bytes = '';
            foreach ($entry['blocks'] as $block) $bytes .= $parts[$block];
            if (strlen($bytes) !== $entry['size'] || !hash_equals($entry['digest'], $this->id($bytes))) {
                throw new \RuntimeException('Entry integrity mismatch');
            }
            $result[$name] = $bytes;
        }
        return $result;
    }
}
