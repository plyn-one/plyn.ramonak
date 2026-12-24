<?php
declare(strict_types=1);

namespace Ramonak\State;

/**
 * Experimental bounded state format, told in docs/state-experiment.md. Pure bytes in/out: database capture and filesystem
 * publication belong to a separate layer. The previous authenticated manifest is the
 * deduplication index. No local metadata is necessary to restore a named state.
 */
final class Repository
{
    public const BLOCK = 262144;
    public const PACK = 4194304;
    public const MAX_STATE = 67108864;
    public const MAX_STREAM_STATE = 536870912;
    public const BLOCK_SIZES = [16384, 65536, 262144, 1048576];
    public const MAX_OBJECT = 8388608 + 28;
    private const MAX_ENTRIES = 4096;
    private const MAX_REFS = 8192;
    private const MAX_STREAM_REFS = 24000;
    private const STREAM_FORMAT = 'ramonak-state/experiment-2';
    public const REGION_FORMAT = 'ramonak-state/experiment-3';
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
    public static function validId(mixed $id): bool { return is_string($id) && preg_match('/^[a-f0-9]{64}$/D', $id) === 1; }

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

    public static function name(mixed $name): bool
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
        if (($m['format'] ?? null) === self::REGION_FORMAT) return RegionLayout::validate($m);
        $v2 = ($m['format'] ?? null) === self::STREAM_FORMAT;
        $limit = $v2 ? self::MAX_STREAM_STATE : self::MAX_STATE;
        $refLimit = $v2 ? self::MAX_STREAM_REFS : self::MAX_REFS;
        if (!is_array($m) || (!$v2 && ($m['format'] ?? null) !== self::FORMAT) || !is_array($m['entries'] ?? null)
            || !is_array($m['blocks'] ?? null) || count($m['entries']) > self::MAX_ENTRIES
            || count($m['blocks']) > $refLimit || !array_key_exists('parent', $m)
            || ($m['parent'] !== null && !self::validId($m['parent']))) throw new \RuntimeException('Invalid manifest');
        $used = [];
        $total = $refs = 0;
        foreach ($m['entries'] as $name => $entry) {
            if (!self::name($name) || !is_array($entry) || !is_int($entry['size'] ?? null)
                || $entry['size'] < 0 || $entry['size'] > $limit
                || !self::validId($entry['digest'] ?? null) || !is_array($entry['blocks'] ?? null)
                || !array_is_list($entry['blocks'])) throw new \RuntimeException('Invalid entry');
            $blockSize = $v2 ? ($entry['block_size'] ?? null) : self::BLOCK;
            if (!in_array($blockSize, self::BLOCK_SIZES, true)) throw new \RuntimeException('Invalid block size');
            $total += $entry['size'];
            $refs += count($entry['blocks']);
            if ($total > $limit || $refs > $refLimit) throw new \RuntimeException('State exceeds bounds');
            $length = 0;
            foreach ($entry['blocks'] as $i => $block) {
                if (!self::validId($block)) throw new \RuntimeException('Invalid block identity');
                $r = $m['blocks'][$block] ?? null;
                if (!is_array($r) || !self::validId($r['pack'] ?? null)
                    || !is_int($r['offset'] ?? null) || !is_int($r['size'] ?? null)
                    || $r['offset'] < 0 || $r['offset'] >= self::PACK || $r['size'] < 1 || $r['size'] > $blockSize
                    || $r['size'] > self::PACK - $r['offset']
                    || ($i < count($entry['blocks']) - 1 && $r['size'] !== $blockSize)) throw new \RuntimeException('Invalid block location');
                $used[$block] = true;
                $length += $r['size'];
            }
            if ($length !== $entry['size']) throw new \RuntimeException('Entry size mismatch');
        }
        if (count($used) !== count($m['blocks'])) throw new \RuntimeException('Unreferenced block in manifest');
        return $m;
    }

    /** Existing bounded bytes API. Retain the original manifest format. */
    public function save(array $entries, ?string $parent = null): array
    {
        if (count($entries) > self::MAX_ENTRIES) throw new \InvalidArgumentException('Too many entries');
        $sources = [];
        foreach ($entries as $name => $bytes) {
            if (!self::name($name) || !is_string($bytes)) throw new \InvalidArgumentException('Invalid logical entry');
            $sources[$name] = ['size' => strlen($bytes), 'block_size' => self::BLOCK,
                'chunks' => static function () use ($bytes): \Generator {
                    for ($offset = 0, $n = strlen($bytes); $offset < $n; $offset += self::BLOCK) {
                        yield substr($bytes, $offset, self::BLOCK);
                    }
                }];
        }
        return $this->saveSources($sources, $parent, false);
    }

    /**
     * Prepared regular files only: caller must supply coherent, immutable captures, not live DBs.
     * Each descriptor has path and optional block_size. Only bounded blocks and packs enter memory.
     */
    public function saveFiles(array $files, ?string $parent = null): array
    {
        return $this->saveSources($this->fileSources($files), $parent, true);
    }

    /** Opt-in v3: explicit group labels for small related files; no implicit bundling. */
    public function saveRegionFiles(array $files, ?string $parent = null, int $threshold = 25): array
    {
        $sources = $this->fileSources($files);
        $previous = $parent === null ? null : $this->manifest($parent);
        return (new RegionLayout($this->idKey,
            fn(string $bytes): string => $this->write('pack', $bytes),
            fn(string $id): string => $this->read('pack', $id),
            fn(array $m): string => $this->write('state', json_encode($m, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
        ))->save($sources, $files, $parent, $previous, $threshold);
    }

    private function fileSources(array $files): array
    {
        if (count($files) > self::MAX_ENTRIES) throw new \InvalidArgumentException('Too many entries');
        $sources = [];
        foreach ($files as $name => $file) {
            if (!self::name($name) || !is_array($file) || !is_string($file['path'] ?? null)
                || !str_starts_with($file['path'], '/') || str_contains($file['path'], "\0")) {
                throw new \InvalidArgumentException('Invalid file source');
            }
            $size = $file['block_size'] ?? self::BLOCK;
            if (!in_array($size, self::BLOCK_SIZES, true)) throw new \InvalidArgumentException('Invalid block size');
            $path = $file['path'];
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || !is_readable($path)) {
                throw new \InvalidArgumentException('Source must be a readable regular file');
            }
            $sources[$name] = ['size' => $stat['size'], 'block_size' => $size,
                'chunks' => static function () use ($path, $stat, $size): \Generator {
                    $h = @fopen($path, 'rb');
                    if (!$h) throw new \RuntimeException('Source open failed');
                    try {
                        self::sameFile($stat, fstat($h));
                        for ($remaining = $stat['size']; $remaining > 0; $remaining -= strlen($part)) {
                            $want = min($remaining, $size);
                            $part = '';
                            while (strlen($part) < $want) {
                                $piece = fread($h, $want - strlen($part));
                                if ($piece === false || $piece === '') throw new \RuntimeException('Source ended early');
                                $part .= $piece;
                            }
                            yield $part;
                        }
                        if (fread($h, 1) !== '') throw new \RuntimeException('Source grew during capture');
                        self::sameFile($stat, fstat($h));
                        clearstatcache(true, $path);
                        self::sameFile($stat, @lstat($path));
                    } finally { fclose($h); }
                }];
        }
        return $sources;
    }

    private static function sameFile(array $expected, array|false $actual): void
    {
        foreach (['dev','ino','mode','size','mtime','ctime'] as $field) {
            if ($actual === false || $expected[$field] !== $actual[$field]) throw new \RuntimeException('Source changed during capture');
        }
    }

    private function saveSources(array $sources, ?string $parent, bool $stream): array
    {
        $limit = $stream ? self::MAX_STREAM_STATE : self::MAX_STATE;
        $refLimit = $stream ? self::MAX_STREAM_REFS : self::MAX_REFS;
        $total = $refs = 0;
        foreach ($sources as $source) {
            $total += $source['size'];
            $refs += (int) ceil($source['size'] / $source['block_size']);
            if ($source['size'] < 0 || $total > $limit || $refs > $refLimit) throw new \InvalidArgumentException('State exceeds bounds');
        }
        ksort($sources, SORT_STRING);
        $previous = $parent === null ? ['entries' => [], 'blocks' => []] : $this->manifest($parent);
        $manifest = ['format' => $stream ? self::STREAM_FORMAT : self::FORMAT, 'parent' => $parent, 'entries' => [], 'blocks' => []];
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
        foreach ($sources as $name => $source) {
            $blocks = [];
            $digest = hash_init('sha256', HASH_HMAC, $this->idKey);
            $length = 0;
            foreach (($source['chunks'])() as $part) {
                if (strlen($part) !== min($source['block_size'], $source['size'] - $length) || $part === '') {
                    throw new \RuntimeException('Invalid source chunk');
                }
                $length += strlen($part);
                hash_update($digest, $part);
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
            if ($length !== $source['size']) throw new \RuntimeException('Source length changed');
            $manifest['entries'][$name] = ['size' => $length, 'digest' => hash_final($digest), 'blocks' => $blocks];
            if ($stream) $manifest['entries'][$name]['block_size'] = $source['block_size'];
        }
        // Identical state is already committed: no new manifest or data is needed.
        if ($parent !== null && $manifest['format'] === $previous['format'] && $manifest['entries'] === $previous['entries']) {
            return ['state' => $parent, 'unchanged' => true, 'logical_bytes' => $total, 'new_blocks' => 0,
                'reused_blocks' => $reused, 'new_packs' => 0, 'new_block_bytes' => 0];
        }
        $flush();
        // Commit last. A failed/interrupted pack upload cannot publish a manifest.
        $id = $this->write('state', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return ['state' => $id, 'unchanged' => false, 'logical_bytes' => $total, 'new_blocks' => $new,
            'reused_blocks' => $reused, 'new_packs' => $packs, 'new_block_bytes' => $newBytes];
    }

    /** Authenticate each pack once, yielding only referenced verified blocks. */
    private function verifiedBlocks(array $m): \Generator
    {
        $groups = [];
        foreach ($m['blocks'] as $block => $location) $groups[$location['pack']][$block] = $location;
        foreach ($groups as $pack => $locations) {
            $compressed = $this->read('pack', $pack);
            $data = @gzuncompress($compressed, self::PACK);
            if ($data === false) throw new \RuntimeException('Invalid compressed pack');
            foreach ($locations as $block => $r) {
                $part = substr($data, $r['offset'], $r['size']);
                if (strlen($part) !== $r['size'] || !hash_equals($block, $this->id($part))) {
                    throw new \RuntimeException('Block integrity mismatch');
                }
                yield $block => $part;
            }
        }
    }

    /** Bounded compatibility API; larger states must use restoreFiles. */
    public function restore(string $state): array
    {
        $m = $this->manifest($state);
        if (array_sum(array_column($m['entries'], 'size')) > self::MAX_STATE) {
            throw new \RuntimeException('Use restoreFiles for large states');
        }
        $result = [];
        if ($m['format'] === self::REGION_FORMAT) {
            foreach ($m['entries'] as $name => $entry) $result[$name] = '';
            // Regional writes are sequential for each file.
            foreach ($this->verifiedWrites($m) as [$name,$offset,$part]) {
                if (strlen($result[$name]) !== $offset) throw new \RuntimeException('Invalid regional write order');
                $result[$name] .= $part;
            }
        } else {
            // Keep the earlier bounded bytes path; avoid repeated copying large strings.
            $parts = iterator_to_array($this->verifiedBlocks($m));
            foreach ($m['entries'] as $name => $entry) {
                $bytes = '';
                foreach ($entry['blocks'] as $block) $bytes .= $parts[$block];
                $result[$name] = $bytes;
            }
        }
        foreach ($m['entries'] as $name => $entry) {
            if (strlen($result[$name]) !== $entry['size'] || !hash_equals($entry['digest'], $this->id($result[$name]))) {
                throw new \RuntimeException('Entry integrity mismatch');
            }
        }
        return $result;
    }

    /** Verified writes for private file output and regional bytes recovery. */
    private function verifiedWrites(array $m): \Generator
    {
        if ($m['format'] === self::REGION_FORMAT) {
            $layout = new RegionLayout($this->idKey,
                fn(string $bytes): string => $this->write('pack', $bytes),
                fn(string $id): string => $this->read('pack', $id),
                fn(array $m): string => $this->write('state', json_encode($m, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
            yield from $layout->writes($m);
            return;
        }
        $uses = [];
        foreach ($m['entries'] as $name => $entry) {
            $offset = 0;
            foreach ($entry['blocks'] as $block) {
                $uses[$block][] = [$name, $offset];
                $offset += $m['blocks'][$block]['size'];
            }
        }
        foreach ($this->verifiedBlocks($m) as $block => $part) {
            foreach ($uses[$block] as [$name, $offset]) yield [$name, $offset, $part];
        }
    }

    /**
     * Restore a complete state into a new private subdirectory of an exclusively controlled root.
     * Scatter verified blocks to their logical offsets on disk, one pack GET at a time.
     * No partial output is returned as a successful state; never overwrite existing files.
     */
    public function restoreFiles(string $state, string $root): array
    {
        $real = realpath($root);
        if ($real === false || is_link($root) || !is_dir($real) || (fileperms($real) & 0077) !== 0) {
            throw new \InvalidArgumentException('Restore root must be a private directory');
        }
        $m = $this->manifest($state);
        // Reject file/directory conflicts before any output is created.
        foreach ($m['entries'] as $name => $_) {
            $prefix = dirname($name);
            while ($prefix !== '.') {
                if (isset($m['entries'][$prefix])) throw new \RuntimeException('Conflicting logical paths');
                $prefix = dirname($prefix);
            }
        }
        $id = bin2hex(random_bytes(16));
        $stage = $real . '/.pending-' . $id;
        $done = $real . '/restored-' . $id;
        if (!mkdir($stage, 0700)) throw new \RuntimeException('Cannot create private restore directory');
        $umask = umask(0077);
        try {
            foreach ($m['entries'] as $name => $entry) {
                $path = $stage . '/' . $name;
                $dir = dirname($path);
                if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new \RuntimeException('Cannot create restore directory');
                $h = fopen($path, 'xb');
                if (!$h) throw new \RuntimeException('Cannot create restored file');
                try {
                    if (!chmod($path, 0600) || !ftruncate($h, $entry['size'])) throw new \RuntimeException('Cannot allocate restored file');
                } finally { fclose($h); }
            }
            foreach ($this->verifiedWrites($m) as [$name, $offset, $part]) {
                    $h = fopen($stage . '/' . $name, 'r+b');
                    if (!$h) throw new \RuntimeException('Cannot open restored file');
                    try {
                        if (fseek($h, $offset) !== 0 || fwrite($h, $part) !== strlen($part) || !fflush($h)) {
                            throw new \RuntimeException('Incomplete restore write');
                        }
                    } finally { fclose($h); }
            }
            foreach ($m['entries'] as $name => $entry) {
                $path = $stage . '/' . $name;
                clearstatcache(true, $path);
                $digest = hash_hmac_file('sha256', $path, $this->idKey);
                if (filesize($path) !== $entry['size'] || $digest === false || !hash_equals($entry['digest'], $digest)) {
                    throw new \RuntimeException('Entry integrity mismatch');
                }
                $h = fopen($path, 'r+b');
                if (!$h) throw new \RuntimeException('Cannot sync restored file');
                try { if (!fsync($h)) throw new \RuntimeException('Cannot sync restored file'); }
                finally { fclose($h); }
            }
            if (file_exists($done) || is_link($done) || !rename($stage, $done)) throw new \RuntimeException('Cannot publish restored directory');
            return ['state' => $state, 'path' => $done, 'entries' => count($m['entries']),
                'logical_bytes' => array_sum(array_column($m['entries'], 'size'))];
        } finally {
            umask($umask);
            if (is_dir($stage)) {
                // Only this invocation's unadvertised private stage; do not follow links.
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $file) {
                    if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
                    else unlink($file->getPathname());
                }
                rmdir($stage);
            }
        }
    }

}
