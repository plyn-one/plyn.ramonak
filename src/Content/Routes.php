<?php
declare(strict_types=1);

namespace Ramonak\Content;

use Ramonak\Db;
use Ramonak\OperationError;
use Ramonak\Site;

/**
 * Paths of a site. A path is unique per site and leads to an item in a language, or redirects (301, 302) or is gone (410).
 * Moving an item to a new path keeps the old one as a 301 to the new: an address once given keeps answering.
 */
final class Routes
{
    public function __construct(private Db $db) {}

    public static function normalize(string $path): string
    {
        $path = '/' . trim(preg_replace('#/+#', '/', $path) ?? '/', '/');
        if (!preg_match('#^/[\p{L}\p{N}._~!$&\'()*+,;=:@/%-]*$#u', $path) || str_contains($path, '/../') || str_ends_with($path, '/..')) {
            throw new OperationError('path_invalid', "Not a path: {$path}");
        }
        return $path;
    }

    /** @return array<string,mixed>|null */
    public function resolve(Site $site, string $path): ?array
    {
        return $this->db->one('SELECT r.id, r.lang, r.item_id, r.status, r.target, i.kind, i.item_key FROM route r LEFT JOIN item i ON i.id = r.item_id
            WHERE r.site_id = ? AND r.path = ?', [$site->id, $path]);
    }

    /**
     * The old address an unknown one ends with, as an earlier engine made them: the same pages under a language prefix
     * (/en/news/x beside /news/x) or links glued to the page they stood on (/news/news/x, /news/a/services/y). The longest
     * redirected path (301, 302 or gone, 410) its last segments equal; one of a single segment only after a language-like
     * prefix or itself (/en/contacts, /news/news). Never the path of a page: a page answers only at its own address.
     *
     * @return array<string,mixed>|null
     */
    public function oldSuffix(Site $site, string $path): ?array
    {
        $segments = explode('/', trim($path, '/'));
        $n = count($segments);
        for ($i = 1; $i < $n && $i <= 8; $i++) {
            $tail = array_slice($segments, $i);
            if (count($tail) === 1 && !($i === 1 && (preg_match('/^[a-z]{2}(-[a-z]{2,4})?$/D', $segments[0]) || $segments[0] === $tail[0]))) {
                continue;
            }
            $route = $this->resolve($site, '/' . implode('/', $tail));
            if ($route !== null && in_array((int) $route['status'], [301, 302, 410], true)) {
                return $route;
            }
        }
        return null;
    }

    /** The home path of a language: its prefix alone, or / for the language without one. */
    public function homePath(Site $site, string $lang): string
    {
        return $site->home($lang);
    }

    /**
     * The languages whose home a visitor can be led to: a page published there, or a redirect. A language declared and not
     * yet filled is not among them.
     * @return list<string> in the order of the site
     */
    public function homes(Site $site): array
    {
        $langs = array_map('strval', array_keys($site->languages));
        $paths = array_map(fn (string $lang): string => $site->home($lang), $langs);
        if ($paths === []) {
            return [];
        }
        $answering = array_flip(array_column($this->db->all('SELECT r.path FROM route r LEFT JOIN publication p ON p.item_id = r.item_id AND p.lang = r.lang AND p.current = 1
            WHERE r.site_id = ? AND r.path IN (' . implode(',', array_fill(0, count($paths), '?')) . ') AND (r.status IN (301, 302) OR (r.status = 200 AND p.id IS NOT NULL))',
            [$site->id, ...$paths]), 'path'));
        return array_values(array_filter($langs, fn (string $lang): bool => isset($answering[$site->home($lang)])));
    }

    /** The path an item answers at in a language, if it has one. */
    public function pathOf(int $itemId, string $lang): ?string
    {
        $path = $this->db->value('SELECT path FROM route WHERE item_id = ? AND lang = ? AND status = 200', [$itemId, $lang]);
        return $path === null ? null : (string) $path;
    }

    /** @return array{path:string, moved_from:?string} */
    public function set(Site $site, int $itemId, string $lang, string $path): array
    {
        $kind = $this->db->value('SELECT kind FROM item WHERE id = ? AND site_id = ?', [$itemId, $site->id]);
        if ($kind === null) throw new OperationError('item_unknown', 'No such item in this site', 404);
        if ($site->isFragment((string) $kind)) throw new OperationError('fragment_route', 'Shared fragments have no page address', 409);
        $path = self::normalize($path);
        $prefix = $site->languages[$lang]['prefix'] ?? throw new OperationError('language_unknown', "The site has no language {$lang}");
        if ($prefix !== '' && $path !== '/' . $prefix && !str_starts_with($path, '/' . $prefix . '/')) {
            throw new OperationError('path_language_mismatch', "A path in {$lang} begins with /{$prefix}/");
        }
        return $this->db->tx(function () use ($site, $itemId, $lang, $path): array {
            $taken = $this->resolve($site, $path);
            if ($taken !== null && $taken['status'] == 200 && (int) $taken['item_id'] !== $itemId) {
                throw new OperationError('path_taken', "{$path} leads to item {$taken['item_key']}", 409);
            }
            $old = $this->pathOf($itemId, $lang);
            if ($old === $path) {
                return ['path' => $path, 'moved_from' => null];
            }
            if ($taken !== null) {
                $this->db->exec('DELETE FROM route WHERE id = ?', [$taken['id']]);
            }
            if ($old !== null) {
                $this->db->exec('UPDATE route SET item_id = NULL, status = 301, target = ? WHERE site_id = ? AND path = ?', [$path, $site->id, $old]);
                // a chain of moves stays one hop: every older address now leads straight to the newest
                $this->db->exec('UPDATE route SET target = ? WHERE site_id = ? AND status IN (301, 302) AND target = ?', [$path, $site->id, $old]);
            }
            $this->db->exec('INSERT INTO route (site_id, path, lang, item_id, status, target, created_at) VALUES (?, ?, ?, ?, 200, NULL, ?)',
                [$site->id, $path, $lang, $itemId, $this->db->now()]);
            return ['path' => $path, 'moved_from' => $old];
        });
    }

    /** Removes a redirect; a path that leads to an item is not a redirect and stays. */
    public function unredirect(Site $site, string $path): void
    {
        $existing = $this->resolve($site, self::normalize($path));
        if ($existing === null || $existing['item_id'] !== null) {
            throw new OperationError('not_a_redirect', "{$path} is not a redirect of the site", 404);
        }
        $this->db->exec('DELETE FROM route WHERE id = ?', [$existing['id']]);
    }

    public function redirect(Site $site, string $path, ?string $target, int $status = 301, ?string $lang = null): void
    {
        $path = self::normalize($path);
        if (!in_array($status, [301, 302, 410], true)) {
            throw new OperationError('status_invalid', 'A redirect is 301, 302 or 410');
        }
        if ($status !== 410 && ($target === null || !(str_starts_with($target, '/') || preg_match('#^https://[^\s]+$#', $target)))) {
            throw new OperationError('target_invalid', 'A redirect leads to a path of the site or an https URL');
        }
        $existing = $this->resolve($site, $path);
        if ($existing !== null && $existing['status'] == 200) {
            throw new OperationError('path_taken', "{$path} leads to item {$existing['item_key']}; move the item instead", 409);
        }
        $lang ??= $site->language($path);
        $this->db->tx(function () use ($site, $path, $target, $status, $lang, $existing): void {
            if ($existing !== null) {
                $this->db->exec('UPDATE route SET status = ?, target = ?, lang = ? WHERE id = ?', [$status, $status === 410 ? null : $target, $lang, $existing['id']]);
            } else {
                $this->db->exec('INSERT INTO route (site_id, path, lang, item_id, status, target, created_at) VALUES (?, ?, ?, NULL, ?, ?, ?)',
                    [$site->id, $path, $lang, $status, $status === 410 ? null : $target, $this->db->now()]);
            }
        });
    }

    /** @return list<array<string,mixed>> */
    public function all(Site $site): array
    {
        return $this->db->all('SELECT r.path, r.lang, r.status, r.target, i.item_key FROM route r LEFT JOIN item i ON i.id = r.item_id
            WHERE r.site_id = ? ORDER BY r.path', [$site->id]);
    }
}
