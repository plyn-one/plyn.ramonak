<?php
declare(strict_types=1);

namespace Ramonak\Render;

use Ramonak\Content\Indexing;
use Ramonak\Db;
use Ramonak\Site;

/**
 * The feed of a site (RSS 2.0), one per language, of the newest published items of one kind, for readers, for whatever
 * passes news on (a channel, a mailing) and for search engines, which take a feed for a sitemap of what is new. site.json
 * `feed`: `kind` (news), `path` (default feed.xml, under the language's prefix), `title` per language (default the site's
 * name), `limit` (default 20). Ordered by the item's own date. Empty on an experimental installation, as the sitemap is.
 */
final class Feed
{
    public function __construct(private Db $db, private bool $experimental) {}

    /** @return array<string,mixed>|null */
    public static function declared(Site $site): ?array
    {
        $feed = $site->declaration['feed'] ?? null;
        return is_array($feed) && is_string($feed['kind'] ?? null) && $feed['kind'] !== '' ? $feed : null;
    }

    /** The path of the feed in a language, or null when the site has none. */
    public static function path(Site $site, string $lang): ?string
    {
        $feed = self::declared($site);
        if ($feed === null || !isset($site->languages[$lang])) {
            return null;
        }
        $prefix = (string) ($site->languages[$lang]['prefix'] ?? '');
        return ($prefix === '' ? '' : '/' . $prefix) . '/' . trim((string) ($feed['path'] ?? 'feed.xml'), '/');
    }

    /** The language whose feed is at a path, or null. */
    public static function languageAt(Site $site, string $path): ?string
    {
        foreach (array_keys($site->languages) as $lang) {
            if (self::path($site, (string) $lang) === $path) {
                return (string) $lang;
            }
        }
        return null;
    }

    public static function title(Site $site, string $lang): string
    {
        $title = (self::declared($site) ?? [])['title'] ?? null;
        $title = is_array($title) ? ($title[$lang] ?? null) : $title;
        return is_string($title) && $title !== '' ? $title : $site->name($lang);
    }

    public function xml(Site $site, string $lang): string
    {
        $feed = self::declared($site) ?? [];
        $limit = max(1, min(100, (int) ($feed['limit'] ?? 20)));
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $items = [];
        if (!$this->experimental && $site->indexable) {
            $rows = $this->db->all("SELECT i.id, r.path, v.fields, p.published_at FROM item i
                JOIN publication p ON p.item_id = i.id AND p.lang = ? AND p.current = 1
                JOIN item_version v ON v.id = p.version_id
                JOIN route r ON r.item_id = i.id AND r.lang = p.lang AND r.status = 200
                WHERE i.site_id = ? AND i.kind = ? AND i.state = 'active'
                ORDER BY json_extract(v.fields, '$.date') DESC, p.published_at DESC, i.id DESC LIMIT " . (2 * $limit),
                [$lang, $site->id, (string) ($feed['kind'] ?? '')]);
            $indexing = new Indexing($this->db);
            foreach ($rows as $r) {
                if (count($items) < $limit && $indexing->open($site, (int) $r['id'], $lang)) {
                    $items[] = $r;
                }
            }
        }
        $self = $site->url((string) self::path($site, $lang));
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>'
            . '<title>' . $e(self::title($site, $lang)) . '</title><link>' . $e($site->url($site->home($lang))) . '</link>'
            . '<description>' . $e(self::title($site, $lang)) . '</description><language>' . $e($lang) . '</language>'
            . '<atom:link href="' . $e($self) . '" rel="self" type="application/rss+xml"/>' . "\n";
        $body = '';
        $newest = 0;
        foreach ($items as $r) {
            $fields = json_decode((string) $r['fields'], true) ?: [];
            $date = (string) ($fields['date'] ?? '');
            // the material's own date, as the page shows it; the day it reached this server only when it has none
            $at = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? (int) strtotime($date . ' 00:00:00 UTC') : (int) $r['published_at'];
            $newest = max($newest, $at);
            $url = $site->url((string) $r['path']);
            $description = trim(html_entity_decode(strip_tags((string) ($fields['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $body .= '<item><title>' . $e(trim((string) ($fields['title'] ?? ''))) . '</title><link>' . $e($url) . '</link>'
                . '<guid isPermaLink="true">' . $e($url) . '</guid><pubDate>' . gmdate(DATE_RSS, $at) . '</pubDate>'
                . ($description !== '' ? '<description>' . $e($description) . '</description>' : '') . "</item>\n";
        }
        if ($newest > 0) {
            $out .= '<lastBuildDate>' . gmdate(DATE_RSS, $newest) . "</lastBuildDate>\n";
        }
        return $out . $body . "</channel></rss>\n";
    }
}
