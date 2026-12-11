<?php
declare(strict_types=1);

namespace Ramonak;

use Ramonak\Http\Response;

/**
 * An archive of explicitly identified, previously public resources, not an upload endpoint.
 * Only an installation administrator may adopt/detach/restore bytes via CLI. The original
 * bytes survive in the site's database and its normal backup even when an old URL expires.
 */
final class PublicResources
{
    public const COMPAT_SECONDS = 366 * 86400;
    private const TYPES = ['js' => 'application/javascript; charset=utf-8', 'html' => 'text/html; charset=utf-8',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'svg' => 'image/svg+xml'];

    public function __construct(private Db $db, private Config $config, private ?\Closure $clock = null) {}

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /** One installation-owned root per site, shared with source publication. */
    public static function relativeRoot(array $roots, string $key): string
    {
        $relative = $roots[$key] ?? null;
        if (!is_string($relative) || !preg_match('~^assets(?:/[A-Za-z0-9][A-Za-z0-9_-]*)*$~D', $relative)) {
            throw new OperationError('site_assets_unconfigured', 'No valid public asset root configured for this site', 409);
        }
        foreach ($roots as $other => $path) {
            if ($other !== $key && is_string($path) && ($path === $relative || str_starts_with($path, $relative . '/') || str_starts_with($relative, $path . '/'))) {
                throw new OperationError('site_assets_unconfigured', 'Asset roots must not overlap between sites', 409);
            }
        }
        return $relative;
    }

    public static function diskRoot(string $documentRoot, array $roots, string $key): string
    {
        $relative = self::relativeRoot($roots, $key);
        $root = realpath($documentRoot);
        if ($root === false) {
            throw new OperationError('site_assets_unconfigured', 'The document root is absent', 409);
        }
        foreach (explode('/', $relative) as $part) {
            $root .= '/' . $part;
            if (is_link($root) || !is_dir($root)) {
                throw new OperationError('site_assets_unconfigured', 'The configured asset directory must exist and not contain symbolic links', 409);
            }
        }
        return $root;
    }

    private function roots(): array
    {
        return (array) $this->config->get('site_asset_roots', []);
    }

    private function suffix(Site $site, string $path): string
    {
        $prefix = '/' . self::relativeRoot($this->roots(), $site->key) . '/';
        $name = substr($path, strlen($prefix));
        if (strlen($path) > 190 || !str_starts_with($path, $prefix)
            || !preg_match('~^(?:[A-Za-z0-9][A-Za-z0-9_.-]*/)*[A-Za-z0-9][A-Za-z0-9_.-]*\.[A-Za-z0-9]+$~D', $name)
            || !isset(self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
            throw new OperationError('resource_path', 'Expected a named resource below this site asset root', 422);
        }
        return $name;
    }

    private function file(Site $site, string $path): string
    {
        $name = $this->suffix($site, $path);
        $root = self::diskRoot((string) $this->config->get('public_dir', dirname((string) $this->config->require('cache_dir'))),
            $this->roots(), $site->key);
        $source = rtrim((string) $this->config->require('sites_dir'), '/') . '/' . $site->key . '/assets/' . $name;
        if (file_exists($source) || is_link($source)) {
            throw new OperationError('resource_managed_code', 'Managed source must use site publication, not resource retirement', 409);
        }
        $parts = explode('/', $name);
        foreach (array_slice($parts, 0, -1) as $part) {
            $root .= '/' . $part;
            if (is_link($root) || !is_dir($root)) {
                throw new OperationError('resource_path', 'Resource directory absent or linked', 409);
            }
        }
        $file = $root . '/' . end($parts);
        clearstatcache(true, $file);
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new OperationError('resource_path', 'Resource must be a regular file', 409);
        }
        return $file;
    }

    /** @return list<array{path:string,sha256:string,mode:string}> */
    private function plan(Site $site, array $items): array
    {
        if (!array_is_list($items) || !$items || count($items) > 200) {
            throw new OperationError('resource_plan', 'Supply 1 to 200 explicit path/hash/mode records', 422);
        }
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item) || count($item) !== 3 || !is_string($item['path'] ?? null)
                || !is_string($item['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $item['sha256'])
                || !in_array($item['mode'] ?? null, ['active', 'compat'], true)) {
                throw new OperationError('resource_plan', 'Expected path, sha256 and mode (active or compat)', 422);
            }
            $this->suffix($site, $item['path']);
            $key = strtolower($item['path']);
            if (isset($seen[$key]) || ($item['mode'] === 'active' && !str_ends_with($key, '.html'))) {
                throw new OperationError('resource_plan', 'Duplicate path or active resource other than HTML', 422);
            }
            $seen[$key] = true;
        }
        return $items;
    }

    private function row(Site $site, string $path): ?array
    {
        $row = $this->db->one('SELECT path, sha256, mode, archived_at, detached_at, expires_at FROM public_resource WHERE site_id = ? AND path = ?', [$site->id, $path]);
        return $row !== null && $row['path'] === $path ? $row : null;
    }

    private function bytes(Site $site, string $sha): string
    {
        $row = $this->db->one('SELECT payload, bytes FROM public_resource_blob WHERE site_id = ? AND sha256 = ?', [$site->id, $sha]);
        $bytes = $row === null ? false : base64_decode((string) $row['payload'], true);
        if ($bytes === false || strlen($bytes) !== (int) $row['bytes'] || hash('sha256', $bytes) !== $sha) {
            throw new OperationError('resource_archive', 'Archived resource checksum is not verified', 409);
        }
        return $bytes;
    }

    private static function fileBytes(string $file, string $sha): string
    {
        if (!is_file($file) || is_link($file) || filesize($file) > 2 * 1024 * 1024
            || ($bytes = file_get_contents($file)) === false || $bytes === '' || hash('sha256', $bytes) !== $sha) {
            throw new OperationError('resource_drift', 'Public file is absent, too large or differs from the checked hash', 409);
        }
        return $bytes;
    }

    private function checkedRow(Site $site, array $item): array
    {
        $row = $this->row($site, $item['path']);
        if (!$row || $row['sha256'] !== $item['sha256'] || $row['mode'] !== $item['mode']) {
            throw new OperationError('resource_archive', 'Explicit resource does not match the archive', 409);
        }
        return $row;
    }

    /** Copy exact existing public bytes into the database, without changing public delivery. */
    public function adopt(Site $site, array $items): array
    {
        return $this->db->tx(function () use ($site, $items): array {
            $items = $this->plan($site, $items);
            $total = 0;
            foreach ($items as $item) {
                $bytes = self::fileBytes($this->file($site, $item['path']), $item['sha256']);
                $total += strlen($bytes);
                if ($total > 20 * 1024 * 1024) throw new OperationError('resource_plan', 'Batch exceeds 20 MiB', 422);
                if ($this->row($site, $item['path']) !== null) {
                    $this->checkedRow($site, $item);
                } else {
                    if ($this->db->value('SELECT 1 FROM public_resource_blob WHERE site_id = ? AND sha256 = ?', [$site->id, $item['sha256']]) === null) {
                        $this->db->exec('INSERT INTO public_resource_blob (site_id, sha256, bytes, payload) VALUES (?, ?, ?, ?)',
                            [$site->id, $item['sha256'], strlen($bytes), base64_encode($bytes)]);
                    }
                    $this->db->exec('INSERT INTO public_resource (site_id, path, sha256, mode, archived_at) VALUES (?, ?, ?, ?, ?)',
                        [$site->id, $item['path'], $item['sha256'], $item['mode'], $this->now()]);
                }
                if ($this->bytes($site, $item['sha256']) !== $bytes) throw new OperationError('resource_archive', 'Stored bytes differ', 409);
            }
            return ['adopted' => count($items), 'bytes' => $total];
        });
    }

    /** Publish the fallback before unlinking any file. Interrupted batches retain all original bytes and delivery. */
    public function detach(Site $site, array $items): array
    {
        $items = $this->plan($site, $items);
        $files = [];
        foreach ($items as $item) {
            $row = $this->checkedRow($site, $item);
            $file = $this->file($site, $item['path']);
            $bytes = $this->bytes($site, $item['sha256']);
            if (!is_file($file)) {
                if ($row['detached_at'] === null) throw new OperationError('resource_drift', 'Unregistered removal', 409);
                continue;
            }
            if (self::fileBytes($file, $item['sha256']) !== $bytes) throw new OperationError('resource_drift', 'Public bytes differ', 409);
            $files[$item['path']] = [$item, $file];
        }
        $now = $this->now();
        $this->db->tx(function () use ($site, $files, $now): void {
            foreach ($files as [$item, $file]) {
                $this->db->exec('UPDATE public_resource SET detached_at = ?, expires_at = ? WHERE site_id = ? AND path = ?',
                    [$now, $item['mode'] === 'compat' ? $now + self::COMPAT_SECONDS : null, $site->id, $item['path']]);
            }
        });
        foreach ($files as [$item, $file]) {
            $response = $this->serve($site, $item['path']);
            if ($response === null || $response->status !== 200 || hash('sha256', $response->body) !== $item['sha256']) {
                throw new OperationError('resource_archive', 'Fallback not verified; no further removal', 409);
            }
        }
        foreach ($files as [$item, $file]) {
            self::fileBytes($this->file($site, $item['path']), $item['sha256']);
            if (!unlink($file)) throw new OperationError('resource_detach_incomplete', 'Removal incomplete; archived fallback remains available', 500);
        }
        return ['detached' => count($files), 'already_detached' => count($items) - count($files), 'compat_seconds' => self::COMPAT_SECONDS];
    }

    private static function write(string $file, string $bytes, int $mode): void
    {
        $temp = tempnam(dirname($file), '.resource-');
        if ($temp === false) throw new OperationError('resource_write', 'Cannot stage resource', 500);
        try {
            if (file_put_contents($temp, $bytes) !== strlen($bytes) || !chmod($temp, $mode)
                || file_exists($file) || is_link($file) || !rename($temp, $file)) {
                throw new OperationError('resource_write', 'Cannot restore resource without overwriting', 409);
            }
        } finally {
            if (is_file($temp)) @unlink($temp);
        }
    }

    /** Explicit rollback, not automatic republication of an expired resource. */
    public function restore(Site $site, array $items): array
    {
        $items = $this->plan($site, $items);
        $missing = [];
        foreach ($items as $item) {
            $this->checkedRow($site, $item);
            $file = $this->file($site, $item['path']);
            $bytes = $this->bytes($site, $item['sha256']);
            if (is_file($file)) self::fileBytes($file, $item['sha256']);
            else $missing[] = [$file, $bytes];
        }
        foreach ($missing as [$file, $bytes]) self::write($file, $bytes, 0644);
        $this->db->tx(function () use ($site, $items): void {
            foreach ($items as $item) {
                $this->db->exec('UPDATE public_resource SET detached_at = NULL, expires_at = NULL WHERE site_id = ? AND path = ?', [$site->id, $item['path']]);
            }
        });
        return ['restored' => count($missing), 'already_present' => count($items) - count($missing)];
    }

    /** Recover historical source for inspection in a normal private workspace, never by republishing it. */
    public function export(Site $site, array $items, Storage $storage): array
    {
        $items = $this->plan($site, $items);
        foreach ($items as $item) {
            $this->checkedRow($site, $item);
            $this->bytes($site, $item['sha256']);
        }
        $workspace = $storage->create('work', 'public-resources:' . $site->key, 'Read exact archived public source bytes');
        foreach ($items as $item) {
            $file = $workspace['path'] . '/' . $this->suffix($site, $item['path']);
            if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0700, true)) {
                throw new OperationError('resource_write', 'Cannot create private export directory', 500);
            }
            self::write($file, $this->bytes($site, $item['sha256']), 0600);
        }
        return ['workspace' => $workspace['id'], 'path' => $workspace['path'], 'exported' => count($items)];
    }

    /** Metadata only, never raw payloads. */
    public function status(Site $site): array
    {
        $rows = $this->db->all('SELECT r.path, r.sha256, r.mode, r.archived_at, r.detached_at, r.expires_at, b.bytes FROM public_resource r JOIN public_resource_blob b ON b.site_id = r.site_id AND b.sha256 = r.sha256 WHERE r.site_id = ? ORDER BY r.path', [$site->id]);
        foreach ($rows as &$row) {
            $row['static_present'] = is_file($this->file($site, $row['path']));
            $row['expired'] = $row['expires_at'] !== null && (int) $row['expires_at'] <= $this->now();
        }
        unset($row);
        return ['resources' => $rows, 'unique_blobs' => (int) $this->db->value('SELECT COUNT(*) FROM public_resource_blob WHERE site_id = ?', [$site->id])];
    }

    /** Exact, scoped GET/HEAD fallback; unknown and still-staged resources fall through. */
    public function serve(Site $site, string $path): ?Response
    {
        if (!str_starts_with($path, '/assets/') || !isset($this->roots()[$site->key])) return null;
        try {
            $this->suffix($site, $path);
        } catch (OperationError) {
            return null;
        }
        $row = $this->row($site, $path);
        if ($row === null || $row['detached_at'] === null) return null;
        $headers = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff'];
        if ($row['expires_at'] !== null && (int) $row['expires_at'] <= $this->now()) {
            return new Response(410, '', $headers);
        }
        $headers['Content-Type'] = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))];
        return new Response(200, $this->bytes($site, $row['sha256']), $headers);
    }

    public function needsEngine(): bool
    {
        return $this->db->value('SELECT 1 FROM public_resource WHERE detached_at IS NOT NULL LIMIT 1') !== null;
    }
}
