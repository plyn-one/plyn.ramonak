<?php
declare(strict_types=1);

namespace Ramonak\Stats;

use Ramonak\Db;
use Ramonak\Http\Request;
use Ramonak\OperationError;
use Ramonak\Content\Routes;
use Ramonak\Search\Index;
use Ramonak\Site;

/**
 * Visits the pages of a site tell of themselves (site.json visits: true, seen.js), kept at once and without the web
 * server's access log, which a hosting may cut, change or not give. Of the visitor nothing is kept that leads to a person:
 * the address serves to find the country and is forgotten; requests are joined into a visit by a keyed hash whose key is
 * random, lives one day (var/visit-key) and is then overwritten, and the hash itself is removed once its day is over
 * (forget). A form sent marks its visit as ended with a message: neither which one, nor the moment it was sent.
 */
final class Direct
{
    /** pages one visit is kept with at most: more are not read by a person */
    private const MOST = 300;

    private ?GeoIp $geo = null;

    public function __construct(private Db $db, private Stats $stats, private Routes $routes, private string $varDir) {}

    public static function declared(Site $site): bool
    {
        return ($site->declaration['visits'] ?? false) === true;
    }

    /** A page was opened. @return bool whether the request was one of the site's pages telling so; a robot's is, and is not kept */
    public function seen(Site $site, Request $request): bool
    {
        parse_str($request->query, $q);
        $text = fn (string $k): string => is_string($q[$k] ?? null) && mb_check_encoding($q[$k], 'UTF-8') ? $q[$k] : '';
        if (!self::own($site, $request)) {
            return false;
        }
        try {
            $path = Routes::normalize(rawurldecode($text('p')));
        } catch (OperationError) {
            return false;
        }
        $search = Index::declared($site) !== null && Index::languageAt($site, $path) !== null;
        if (!$search && (int) ($this->routes->resolve($site, $path)['status'] ?? 0) !== 200) {
            return false;
        }
        if (Classify::robot((string) $request->header('user-agent'))) {
            return true;
        }
        $now = $this->db->now();
        $from = (string) preg_replace('/[?#].*$/s', '', $text('r'));
        $source = Classify::source($request->query, $from, array_keys($site->domains));
        $phrase = $search ? Classify::mask($text('s')) : '';
        $this->db->tx(function () use ($site, $request, $path, $search, $phrase, $source, $now): void {
            $visit = $this->visit($site, $request, $now) ?? $this->begin($site, $request, $now, $source, $site->language($path));
            if ((int) $visit['pages'] >= self::MOST) {
                return;
            }
            $arrival = $source['source'] === 'direct' ? null
                : json_encode(['referrer' => $source['referrer'], 'source' => $source['source'], 'source_name' => $source['source_name']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // the page tells of itself once it is read, some seconds after the engine answered the search
            $vain = $phrase !== '' && $this->stats->foundNothing($site, $phrase, $now - 60) ? 1 : 0;
            $kept = mb_substr($path, 0, 191);
            $this->db->insert('INSERT INTO stat_hit (visit_id, at, kind, path, detail, entry_id, acquisition, vain) VALUES (?, ?, ?, ?, ?, NULL, ?, ?)',
                [$visit['id'], $now, $search ? 'search' : 'page', $kept, $phrase, $arrival, $vain]);
            $this->db->exec("UPDATE stat_visit SET pages = pages + 1, ended_at = ?, last_page = ?, entry_page = CASE WHEN entry_page = '' THEN ? ELSE entry_page END WHERE id = ?",
                [$now, $kept, $kept, $visit['id']]);
            $this->stats->touch($site->id, (string) $visit['day']);
        });
        return true;
    }

    /** A page of the site tells that a Matomo counted the visit it is in (matomo.js, Matomo). */
    public function measured(Site $site, Request $request): bool
    {
        if (!self::own($site, $request)) {
            return false;
        }
        $visit = $this->visit($site, $request, $this->db->now());
        if ($visit !== null) {
            $this->db->exec('UPDATE stat_visit SET matomo = 1 WHERE id = ? AND matomo = 0', [$visit['id']]);
        }
        return true;
    }

    /** A click a page told of (clicks.js), of a visit of today. */
    public function click(Site $site, Request $request, string $name, string $page): void
    {
        if (!self::own($site, $request) || !str_starts_with($page, '/') || !mb_check_encoding($page, 'UTF-8') || Classify::robot((string) $request->header('user-agent'))) {
            return;
        }
        $now = $this->db->now();
        $visit = $this->visit($site, $request, $now, 12 * 3600);
        if ($visit === null) {
            return;
        }
        if (str_starts_with($name, 'form-send')) {
            $now = (int) $visit['ended_at'];   // the exact moment would name the message, as in lead
        }
        $this->db->insert('INSERT INTO stat_click (visit_id, at, name, path) VALUES (?, ?, ?, ?)', [$visit['id'], $now, $name, mb_substr(rawurldecode($page), 0, 191)]);
        if ($now - (int) $visit['ended_at'] <= Stats::SESSION) {
            $this->db->exec('UPDATE stat_visit SET ended_at = ? WHERE id = ?', [$now, $visit['id']]);
        }
        $this->stats->touch($site->id, (string) $visit['day']);
    }

    /**
     * A form the site kept and did not doubt: its visit ended with a message. The moment written is that of the visit's last
     * page, as the exact one would name the message; without a visit (a page that told nothing) one of a message alone.
     */
    public function lead(Site $site, Request $request, string $form, string $page): void
    {
        $now = $this->db->now();
        $this->db->tx(function () use ($site, $request, $form, $page, $now): void {
            $visit = $this->visit($site, $request, $now, 12 * 3600)
                ?? $this->begin($site, $request, intdiv($now, 3600) * 3600, Classify::source('', '', []), $site->language($page));
            $this->db->insert("INSERT INTO stat_hit (visit_id, at, kind, path, detail, entry_id, vain) VALUES (?, ?, 'lead', ?, ?, NULL, 0)",
                [$visit['id'], $visit['ended_at'], mb_substr($page, 0, 191), $form]);
            $this->db->exec('UPDATE stat_visit SET leads = leads + 1 WHERE id = ?', [$visit['id']]);
            $this->stats->touch($site->id, (string) $visit['day']);
        });
    }

    /** What joined the requests of the visits of past days is removed. @param list<Site> $sites @return int visits */
    public function forget(array $sites): int
    {
        $done = 0;
        foreach ($sites as $site) {
            $done += $this->db->exec("UPDATE stat_visit SET client = '' WHERE site_id = ? AND day < ? AND client <> ''", [$site->id, $this->stats->day($this->db->now())]);
        }
        return $done;
    }

    /** @return array<string,mixed>|null the visit this browser is in, its last page at most $within seconds ago */
    private function visit(Site $site, Request $request, int $now, int $within = Stats::SESSION): ?array
    {
        return $this->db->one('SELECT id, day, pages, ended_at FROM stat_visit WHERE site_id = ? AND client = ? AND ended_at >= ? ORDER BY ended_at DESC, id DESC LIMIT 1',
            [$site->id, $this->client($site, $request, $now), $now - $within]);
    }

    /** @return array<string,mixed> */
    private function begin(Site $site, Request $request, int $at, array $source, string $lang): array
    {
        $this->geo ??= GeoIp::open((string) ($this->stats->config['geoip'] ?? ''));
        $agent = Classify::agent((string) $request->header('user-agent'));
        $day = $this->stats->day($at);
        $id = $this->db->insert('INSERT INTO stat_visit (site_id, client, started_at, ended_at, day, lang, source, source_name, referrer, campaign, country, device, os, browser, medium, term, content, matomo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$site->id, $this->client($site, $request, $this->db->now()), $at, $at, $day, $lang, $source['source'], mb_substr($source['source_name'], 0, 100), mb_substr($source['referrer'], 0, 191),
                mb_substr($source['campaign'], 0, 191), $this->geo?->country($request->client) ?? '', $agent['device'], $agent['os'], $agent['browser'],
                mb_substr($source['medium'] ?? '', 0, 100), mb_substr($source['term'] ?? '', 0, 191), mb_substr($source['content'] ?? '', 0, 191),
                Matomo::of($site) === null ? null : 0]);
        return ['id' => $id, 'day' => $day, 'pages' => 0, 'ended_at' => $at];
    }

    private function client(Site $site, Request $request, int $now): string
    {
        return hash_hmac('sha256', $site->id . "\n" . self::network($request->client) . "\n" . (string) $request->header('user-agent'), $this->key($this->stats->day($now)));
    }

    /** The network of an address (its first 16 bits, of IPv6 48): phones and VPNs change the rest within one visit. */
    private static function network(string $address): string
    {
        $raw = (string) @inet_pton($address);
        if (str_starts_with($raw, str_repeat("\0", 10) . "\xff\xff")) {
            $raw = substr($raw, 12);   // IPv4 written as IPv6
        }
        return bin2hex(substr($raw, 0, strlen($raw) === 4 ? 2 : 6));
    }

    /** The random key of a day; the first request of a day overwrites the key of the day before. */
    private function key(string $day): string
    {
        $h = fopen($this->varDir . '/visit-key', 'c+');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new \RuntimeException('The key of the day cannot be kept in ' . $this->varDir);
        }
        try {
            [$of, $key] = explode(' ', trim((string) stream_get_contents($h)), 2) + ['', ''];
            if ($of !== $day || strlen($key) !== 64) {
                $key = bin2hex(random_bytes(32));
                @chmod($this->varDir . '/visit-key', 0600);
                rewind($h);
                ftruncate($h, 0);
                fwrite($h, $day . ' ' . $key);
                fflush($h);
            }
            return $key;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Whether a page of the site sent the request: browsers name the Origin of every POST. */
    private static function own(Site $site, Request $request): bool
    {
        return isset($site->domains[strtolower((string) parse_url((string) $request->header('origin'), PHP_URL_HOST))]);
    }
}
