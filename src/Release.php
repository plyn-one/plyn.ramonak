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
        private ?int $siteKeep = null,
        private array $siteAssetRoots = [],
    ) {}

    /**
     * A site's files (its site.json and templates, from its owner's repository) put in place of the running ones, under the
     * same lock and log as a release of the engine: the new files are copied beside the running ones, switched in, the
     * site's row synced from its site.json and its built pages removed; if a site that answered before does not after,
     * the running files come back by themselves. The files replaced are kept in var/sites/<site>/ (the last ones, as
     * releases), so site:rollback returns to them.
     * @return array<string,mixed>
     */
    public function site(string $key, string $from, string $by, bool $withAssets = false): array
    {
        $live = $this->siteDir($key);
        if (!is_file($from . '/site.json') || !is_array(json_decode((string) file_get_contents($from . '/site.json'), true))) {
            throw new OperationError('site_files', 'The source holds no site.json of a site', 422);
        }
        if (is_link($from) || file_exists($from . '/' . self::ASSET_UNDO) || is_link($from . '/' . self::ASSET_UNDO)
            || (!$withAssets && (file_exists($from . '/assets') || is_link($from . '/assets')))) {
            throw new OperationError('site_assets_source', 'Use site:deploy-assets for an explicit code asset tree; reserved files are not source', 422);
        }
        return $this->locked($by, 'site ' . $key, function () use ($key, $from, $by, $live, $withAssets): array {
            if (is_link($live) || ($withAssets && !is_file($live . '/site.json'))) {
                throw new OperationError('site_assets_source', 'Asset publication requires a running site to roll back to', 409);
            }
            $plan = $withAssets ? $this->assetPlan($key, $from, $live) : null;
            $staged = dirname($live) . '/.' . $key . '.new-' . bin2hex(random_bytes(4));
            $kept = null;
            $switched = $assetsStarted = false;
            try {
                self::copyTree($from, $staged);
                if (!$withAssets && is_dir($live . '/assets')) {
                    self::copyTree($live . '/assets', $staged . '/assets');
                }
                $hash = self::treeHash($staged);
                if (is_dir($live) && self::treeHash($live) === $hash && empty($plan['files'])) {
                    return ['site' => $key, 'files' => $hash, 'unchanged' => true];
                }
                $broken = ($this->probe)();
                $writes = empty($plan['files']) ? [] : $this->assetWrites($key, $plan, true, true);
                $kept = $this->keepSite($key, $live);
                if ($writes) {
                    $undo = $kept . '/' . self::ASSET_UNDO;
                    $encoded = json_encode($plan, JSON_THROW_ON_ERROR);
                    if (file_exists($undo) || is_link($undo) || file_put_contents($undo, $encoded) !== strlen($encoded) || !chmod($undo, 0600)) {
                        throw new OperationError('site_assets_snapshot', 'Could not retain previous code assets', 500);
                    }
                }
                if (!rename($staged, $live)) {
                    throw new OperationError('site_files', 'Could not switch site files', 500);
                }
                $switched = true;
                if ($writes) {
                    $assetsStarted = true;
                    self::writeAssets($writes);
                }
                $this->refreshSite($key);
                $failing = array_diff_key(($this->probe)(), $broken);
                if ($failing && $kept !== null) {
                    throw new OperationError('site_failing', "The new files of {$key} did not answer on " . self::answers($failing), 500);
                }
            } catch (\Throwable $e) {
                try {
                    if ($assetsStarted) {
                        self::writeAssets($this->assetWrites($key, $plan, false, false));
                    }
                    if ($switched) {
                        $this->keepSite($key, $live, '-failed');
                    }
                    if ($kept !== null) {
                        $undo = $kept . '/' . self::ASSET_UNDO;
                        if (is_file($undo) && !unlink($undo)) {
                            throw new \RuntimeException('Cannot clear the consumed asset snapshot');
                        }
                        if (!rename($kept, $live)) {
                            throw new \RuntimeException('Cannot restore the preceding site tree');
                        }
                        if ($switched) {
                            $this->refreshSite($key);
                        }
                    }
                } catch (\Throwable $rollback) {
                    $this->log(['by' => $by, 'site' => $key, 'kept' => $kept, 'result' => 'site_rollback_failed']);
                    throw new OperationError('site_rollback_failed', 'Site publication failed and its rollback is unconfirmed; retain snapshots and inspect state', 500);
                }
                if ($switched) {
                    $this->log(['by' => $by, 'site' => $key, 'files' => $hash, 'result' => $kept === null ? 'site_failed' : 'site_returned']);
                }
                throw $e;
            } finally {
                self::removeTree($staged);
            }
            $this->log(['by' => $by, 'site' => $key, 'files' => $hash, 'kept' => $kept, 'result' => 'site_released',
                'assets' => array_keys($plan['files'] ?? [])]);
            return ['site' => $key, 'files' => $hash, 'kept' => $kept, 'removed' => $this->pruneSite($key),
                'assets' => array_keys($plan['files'] ?? [])];
        });
    }

    /** Back to the files a site had before its last deploy. @return array<string,mixed> */
    public function siteRollback(string $key, string $by): array
    {
        $live = $this->siteDir($key);
        return $this->locked($by, 'site rollback ' . $key, function () use ($key, $by, $live): array {
            $snapshots = $this->siteSnapshots($key, true);
            if ($snapshots === []) {
                throw new OperationError('site_no_previous', "There are no earlier files of {$key} to go back to", 409);
            }
            $to = $snapshots[0];
            $undo = $to . '/' . self::ASSET_UNDO;
            $plan = null;
            $writes = [];
            if (file_exists($undo) || is_link($undo)) {
                if (is_link($undo) || !is_file($undo)) {
                    throw new OperationError('site_assets_snapshot', 'Invalid asset snapshot', 409);
                }
                $plan = json_decode((string) file_get_contents($undo), true, 512, JSON_THROW_ON_ERROR);
                $writes = $this->assetWrites($key, $plan, false, true);
            }
            $broken = ($this->probe)();
            $kept = $this->keepSite($key, $live, '-rolled-back');
            $switched = $assetsStarted = false;
            try {
                if (!rename($to, $live)) {
                    throw new OperationError('site_files', 'Could not switch to the previous site tree', 500);
                }
                $switched = true;
                if ($writes) {
                    $assetsStarted = true;
                    self::writeAssets($writes);
                }
                $this->refreshSite($key);
                $failing = array_diff_key(($this->probe)(), $broken);
                if ($failing) {
                    throw new OperationError('site_failing', 'The previous site files no longer answer on ' . self::answers($failing), 500);
                }
                if ($plan !== null && !unlink($live . '/' . self::ASSET_UNDO)) {
                    throw new OperationError('site_assets_snapshot', 'Could not clear the consumed asset snapshot', 500);
                }
            } catch (\Throwable $e) {
                try {
                    if ($assetsStarted) {
                        self::writeAssets($this->assetWrites($key, $plan, true, false));
                    }
                    if ($switched && !rename($live, $to)) {
                        throw new \RuntimeException('Cannot return the snapshot');
                    }
                    if ($kept !== null && !rename($kept, $live)) {
                        throw new \RuntimeException('Cannot restore the running site');
                    }
                    if ($switched && $kept !== null) {
                        $this->refreshSite($key);
                    }
                } catch (\Throwable $rollback) {
                    $this->log(['by' => $by, 'site' => $key, 'kept' => $kept, 'result' => 'site_rollback_failed']);
                    throw new OperationError('site_rollback_failed', 'Site rollback is unconfirmed; retain snapshots and inspect state', 500);
                }
                throw $e;
            }
            $this->log(['by' => $by, 'site' => $key, 'to' => basename($to), 'result' => 'site_rolled_back', 'failing' => $failing]);
            return ['site' => $key, 'to' => basename($to), 'failing' => $failing];
        });
    }

    private const ASSET_UNDO = '.ramonak-assets-undo.json';

    private function assetRoot(string $key): string
    {
        $relative = $this->siteAssetRoots[$key] ?? null;
        if (!is_string($relative) || !preg_match('~^assets(?:/[A-Za-z0-9][A-Za-z0-9_-]*)*$~D', $relative)) {
            throw new OperationError('site_assets_unconfigured', 'No valid public code asset root configured for this site', 409);
        }
        foreach ($this->siteAssetRoots as $other => $path) {
            if ($other !== $key && is_string($path) && ($path === $relative || str_starts_with($path, $relative . '/') || str_starts_with($relative, $path . '/'))) {
                throw new OperationError('site_assets_unconfigured', 'Code asset roots must not overlap between sites', 409);
            }
        }
        $root = realpath($this->documentRoot);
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

    private static function assetName(string $name): void
    {
        if (strlen($name) > 160 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*\.(?:css|js)$/D', $name)) {
            throw new OperationError('site_assets_source', 'Only named CSS and JS source files are managed; no subdirectories or other file types', 422);
        }
    }

    private static function assetBytes(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new OperationError('site_assets_path', 'A code asset must be a regular file, not a symbolic link', 409);
        }
        if (!file_exists($path)) {
            return null;
        }
        if (filesize($path) > 10 * 1024 * 1024 || ($bytes = file_get_contents($path)) === false) {
            throw new OperationError('site_assets_source', 'Code asset is unreadable or larger than 10 MiB', 422);
        }
        return $bytes;
    }

    /** Capture only changed code files, not unrelated data or media. Existing unowned files can only be adopted byte-for-byte. */
    private function assetPlan(string $key, string $from, string $live): array
    {
        $root = $this->assetRoot($key);
        $source = $from . '/assets';
        $previous = $live . '/assets';
        if (!is_dir($source) || is_link($source) || is_link($previous)) {
            throw new OperationError('site_assets_source', 'An explicit regular assets directory is required', 422);
        }
        $names = array_values(array_diff(scandir($source) ?: [], ['.', '..']));
        if (!$names || count($names) > 200) {
            throw new OperationError('site_assets_source', 'Expected 1 to 200 code asset files', 422);
        }
        $plan = ['root' => $this->siteAssetRoots[$key], 'files' => []];
        $total = 0;
        foreach ($names as $name) {
            self::assetName($name);
            $next = self::assetBytes($source . '/' . $name);
            if ($next === null) {
                throw new OperationError('site_assets_source', 'Code asset disappeared from the source', 409);
            }
            $old = self::assetBytes($root . '/' . $name);
            if (preg_match('/-([0-9a-f]{10,64})\.(?:css|js)$/D', $name, $version)
                && (!str_starts_with(hash('sha256', $next), $version[1]) || ($old !== null && $old !== $next))) {
                throw new OperationError('site_assets_version', 'A content-versioned asset must match its SHA-256 name and must not change in place', 422);
            }
            $managed = self::assetBytes($previous . '/' . $name);
            if (($managed !== null && $old !== $managed) || ($managed === null && $old !== null && $old !== $next)) {
                throw new OperationError('site_assets_drift', 'The public asset differs from the managed source; adopt existing files exactly before changing them', 409);
            }
            $total += strlen($next) + strlen($old ?? '');
            if ($total > 20 * 1024 * 1024) {
                throw new OperationError('site_assets_source', 'Code asset publication exceeds 20 MiB', 422);
            }
            if ($old !== $next) {
                $plan['files'][$name] = ['before' => $old === null ? null : base64_encode($old), 'after' => base64_encode($next)];
            }
        }
        return $plan;
    }

    /** Validate every path, recorded value and expected byte sequence before changing any public asset. */
    private function assetWrites(string $key, array $plan, bool $forward, bool $verify): array
    {
        $root = $this->assetRoot($key);
        if (($plan['root'] ?? null) !== $this->siteAssetRoots[$key] || !is_array($plan['files'] ?? null)) {
            throw new OperationError('site_assets_snapshot', 'Asset snapshot destination does not match the installation', 409);
        }
        $writes = [];
        foreach ($plan['files'] as $name => $pair) {
            self::assetName((string) $name);
            if (!is_array($pair) || !array_key_exists('before', $pair) || !is_string($pair['after'] ?? null)
                || ($pair['before'] !== null && !is_string($pair['before']))) {
                throw new OperationError('site_assets_snapshot', 'Invalid code asset snapshot', 409);
            }
            $before = $pair['before'] === null ? null : base64_decode($pair['before'], true);
            $after = base64_decode($pair['after'], true);
            if ($before === false || $after === false) {
                throw new OperationError('site_assets_snapshot', 'Invalid code asset bytes in snapshot', 409);
            }
            $path = $root . '/' . $name;
            $actual = self::assetBytes($path);
            if ($verify && $actual !== ($forward ? $before : $after)) {
                throw new OperationError('site_assets_drift', 'Public asset changed since the publication snapshot; refuse to overwrite it', 409);
            }
            $writes[$path] = $forward ? $after : $before;
        }
        return $writes;
    }

    private static function writeAssets(array $writes): void
    {
        foreach ($writes as $path => $bytes) {
            self::assetBytes($path);
            if ($bytes === null) {
                if (file_exists($path) && !unlink($path)) {
                    throw new OperationError('site_assets_write', 'Could not remove a code asset created by the publication', 500);
                }
                continue;
            }
            $tmp = tempnam(dirname($path), '.ramonak-asset-');
            if ($tmp === false) {
                throw new OperationError('site_assets_write', 'Could not stage a code asset', 500);
            }
            try {
                if (file_put_contents($tmp, $bytes) !== strlen($bytes) || !chmod($tmp, 0644) || !rename($tmp, $path)) {
                    throw new OperationError('site_assets_write', 'Could not publish a code asset', 500);
                }
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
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
        if (is_link($this->base . '/var/sites') || is_link($dir) || is_link($live)) {
            throw new OperationError('release_storage', 'Snapshot or live directories must not be symbolic links', 409);
        }
        @mkdir($dir, 0755, true);
        $to = $dir . '/' . gmdate('Ymd\THis\Z') . $suffix;
        for ($n = 2; file_exists($to); $n++) {
            $to = $dir . '/' . gmdate('Ymd\THis\Z') . '-' . $n . $suffix;
        }
        if (!rename($live, $to)) {
            throw new OperationError('site_files', 'Could not keep the running site files', 500);
        }
        return $to;
    }

    /** The site's row from its site.json, then its built pages removed, by the running release. */
    private function refreshSite(string $key): void
    {
        $current = $this->base . '/releases/' . $this->current();
        if (($this->run)($current, ['site:sync', $key]) !== 0 || ($this->run)($current, ['cache:purge', $key]) !== 0) {
            throw new OperationError('site_refresh', 'Site synchronization or cache invalidation failed', 500);
        }
    }

    /** Recognized snapshots only, newest first. Failed and rolled-back files are not rollback targets. */
    private function siteSnapshots(string $key, bool $rollbackable = false): array
    {
        $this->siteDir($key);
        $root = $this->base . '/var/sites';
        $dir = $root . '/' . $key;
        if (is_link($root) || is_link($dir)) {
            throw new OperationError('release_storage', 'Snapshot directories must not be symbolic links', 409);
        }
        $kept = array_values(array_filter(glob($dir . '/*', GLOB_ONLYDIR) ?: [], static function (string $d) use ($rollbackable): bool {
            return !is_link($d) && is_file($d . '/site.json') && !is_link($d . '/site.json')
                && preg_match('/^[0-9]{8}T[0-9]{6}Z(?:-[0-9]+)?(?:-failed|-rolled-back)?$/D', basename($d))
                && (!$rollbackable || (!str_ends_with($d, '-failed') && !str_ends_with($d, '-rolled-back')));
        }));
        usort($kept, static fn ($a, $b) => strnatcmp(basename($b), basename($a)));
        return $kept;
    }

    private function sitePrunePlan(string $key): array
    {
        $all = $this->siteSnapshots($key);
        $rollbackable = $this->siteSnapshots($key, true);
        $protected = array_slice($rollbackable, 0, 1);
        $limit = max(1, $this->siteKeep ?? $this->keep);
        $keep = array_merge($protected, array_slice(array_values(array_diff($all, $protected)), 0, $limit - count($protected)));
        return array_values(array_diff($all, $keep));
    }

    /** @return list<string> the removed snapshot names */
    private function pruneSite(string $key): array
    {
        $removed = [];
        foreach ($this->sitePrunePlan($key) as $dir) {
            self::removeChecked($dir);
            $removed[] = basename($dir);
        }
        return $removed;
    }

    /**
     * Preview or apply retention without a new deployment, under the same release lock. Only configured,
     * live sites are considered. Current and actual previous engine releases always stay.
     */
    public function retention(bool $dryRun, string $by, array $siteKeys): array
    {
        return $this->locked($by, 'release retention', function () use ($dryRun, $by, $siteKeys): array {
            $current = $this->current();
            if ($current === null) {
                throw new OperationError('release_storage', 'Cannot identify current release', 409);
            }
            $previous = $this->previous();
            $engine = $this->enginePrunePlan($current, $previous);
            $sites = [];
            foreach ($siteKeys as $key) {
                $live = $this->siteDir($key);
                if (is_link($live) || !is_file($live . '/site.json')) {
                    throw new OperationError('release_storage', "Cannot identify live files of {$key}", 409);
                }
                $sites[$key] = $this->sitePrunePlan($key);
            }
            $plan = ['releases' => $engine, 'sites' => array_map(static fn ($dirs) => array_map('basename', $dirs), $sites)];
            if (!$dryRun) {
                if (($this->probe)() !== []) {
                    throw new OperationError('release_storage', 'Some sites do not answer; retain rollback files', 409);
                }
                foreach ($engine as $name) {
                    self::removeChecked($this->base . '/releases/' . $name);
                }
                foreach ($sites as $dirs) {
                    foreach ($dirs as $dir) {
                        self::removeChecked($dir);
                    }
                }
                $this->log(['by' => $by, 'result' => 'retention_pruned', 'removed' => $plan]);
            }
            return ['dry_run' => $dryRun, 'current' => $current, 'previous' => $previous,
                'releases_keep' => max(2, $this->keep), 'site_snapshots_keep' => max(1, $this->siteKeep ?? $this->keep),
                'eligible' => $plan, 'removed' => $dryRun ? [] : $plan];
        });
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
        if (is_link($from) || !mkdir($to, 0755, true)) {
            throw new OperationError('site_files', 'Cannot stage the source tree', 422);
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            $target = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
            if ($f->isLink()) {
                throw new OperationError('site_files', 'Symbolic links are not site source', 422);
            }
            if ($f->isDir()) {
                if (!mkdir($target, 0755, true)) {
                    throw new OperationError('site_files', 'Could not stage the site directory', 500);
                }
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

    /** The recognized releases of the installation, newest first. @return list<string> */
    private function releases(): array
    {
        $root = $this->base . '/releases';
        if (is_link($root)) {
            throw new OperationError('release_storage', 'Release directory must not be a symbolic link', 409);
        }
        $dirs = array_filter(glob($root . '/*', GLOB_ONLYDIR) ?: [], static function ($d): bool {
            if (is_link($d) || !preg_match('/^[0-9a-f]{12}$/D', basename($d))
                || !is_file($d . '/bin/ramonak') || !is_file($d . '/RELEASE') || is_link($d . '/RELEASE')) {
                return false;
            }
            $commit = trim((string) file_get_contents($d . '/RELEASE'));
            return preg_match('/^[0-9a-f]{40}$/D', $commit) && substr($commit, 0, 12) === basename($d);
        });
        usort($dirs, static fn ($a, $b) => (filemtime($b) <=> filemtime($a)) ?: strcmp($b, $a));
        return array_map('basename', $dirs);
    }

    private function enginePrunePlan(string $current, ?string $previous): array
    {
        $all = $this->releases();
        $protected = array_values(array_unique(array_filter([$current, $previous], static fn ($x) => $x !== null)));
        if (array_diff($protected, $all)) {
            throw new OperationError('release_storage', 'Current or previous release is not recognized; retain all files', 409);
        }
        $others = array_values(array_diff($all, $protected));
        return array_slice($others, max(0, max(2, $this->keep) - count($protected)));
    }

    /** @return list<string> the releases removed */
    private function prune(string $current, ?string $previous): array
    {
        try {
            $removed = $this->enginePrunePlan($current, $previous);
        } catch (OperationError $e) {
            $this->log(['result' => 'retention_deferred', 'reason' => $e->error]);
            return [];
        }
        foreach ($removed as $name) {
            self::removeChecked($this->base . '/releases/' . $name);
        }
        foreach (glob($this->base . '/releases/*.tmp-*', GLOB_ONLYDIR) ?: [] as $stale) {
            if (!is_link($stale) && preg_match('/^[0-9a-f]{12}\.tmp-[0-9a-f]{8}$/D', basename($stale))
                && filemtime($stale) < time() - 3600) {
                self::removeChecked($stale);
            }
        }
        return $removed;
    }

    private static function removeChecked(string $path): void
    {
        self::removeTree($path);
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new OperationError('release_storage', 'Could not remove retained release files', 500);
        }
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
