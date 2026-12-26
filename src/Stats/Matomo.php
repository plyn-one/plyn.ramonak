<?php
declare(strict_types=1);

namespace Ramonak\Stats;

use Ramonak\Db;
use Ramonak\Site;

/**
 * A Matomo of the owner that counts a site beside the engine, to compare the two: site.json matomo {"url": its address,
 * "site": the number of the site there, "dimension"?: the number of a visit dimension}, with visits: true. Its own script
 * counts a page once the page has loaded (matomo.js). Where it did not, since a browser blocks it or the page was left too
 * soon, the engine knows of the visit and tells Matomo the least of it once it has ended: the pages, their time, the
 * country and the page it came from; not the address, nor the browser. The dimension marks such a visit, so that a
 * comparison can leave it out. For that Matomo asks a token: config matomo, by site key; without one nothing is told.
 */
final class Matomo
{
    public const POLICY = 'ramonak-matomo';
    /** the value of the dimension in a visit the site told of */
    public const TOLD = 'told by the site';
    /** a visit is told this long after its last page, and no longer once Matomo has summed its day long ago */
    private const ENDED = Stats::SESSION;
    private const LATE = 2 * 86400;
    private const VISITS = 50;

    /** @param array<string,string> $tokens by site key @param (\Closure(string,string):array{int,string})|null $post for tests */
    public function __construct(private Db $db, private array $tokens, public ?\Closure $post = null) {}

    /** @return array{url:string,site:int,dimension:?int}|null */
    public static function of(Site $site): ?array
    {
        $m = $site->declaration['matomo'] ?? null;
        if ($m === null || !Direct::declared($site)) {
            return null;
        }
        $url = is_array($m) ? rtrim((string) ($m['url'] ?? ''), '/') : '';
        if (!preg_match('~^https://[a-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._/-]+)?$~', $url) || !is_int($m['site'] ?? null) || $m['site'] < 1
            || !(($m['dimension'] ?? null) === null || (is_int($m['dimension']) && $m['dimension'] > 0))) {
            throw new \InvalidArgumentException('site.json matomo: {"url": "https://…", "site": number, "dimension"?: number}');
        }
        return ['url' => $url, 'site' => $m['site'], 'dimension' => $m['dimension'] ?? null];
    }

    /** What the pages of the site need for it, by directive of their Content-Security-Policy. @return array<string,list<string>> */
    public static function sources(Site $site): array
    {
        $m = self::of($site);
        return $m === null ? [] : ['script-src' => [$m['url'] . '/matomo.js'], 'img-src' => [$m['url'] . '/matomo.php'],
            'connect-src' => [$m['url'] . '/matomo.php'], 'trusted-types' => [self::POLICY]];
    }

    /** Tells of the ended visits Matomo did not count. @param list<Site> $sites @return int visits told */
    public function tell(array $sites): int
    {
        $told = 0;
        foreach ($sites as $site) {
            $m = self::of($site);
            $token = $this->tokens[$site->key] ?? '';
            if ($m === null || !is_string($token) || $token === '') {
                continue;
            }
            $now = $this->db->now();
            $visits = $this->db->all('SELECT id, ended_at, country, referrer, campaign FROM stat_visit WHERE site_id = ? AND matomo = 0 AND ended_at BETWEEN ? AND ? AND pages > 0 ORDER BY ended_at, id LIMIT ' . self::VISITS,
                [$site->id, $now - self::LATE, $now - self::ENDED]);
            if ($visits === []) {
                continue;
            }
            $ids = array_map(fn (array $v): int => (int) $v['id'], $visits);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $hits = [];
            foreach ($this->db->all("SELECT visit_id, at, kind, path, detail FROM stat_hit WHERE visit_id IN ({$marks}) ORDER BY id", $ids) as $h) {
                $hits[(int) $h['visit_id']][] = $h;
            }
            $requests = [];
            foreach ($visits as $v) {
                array_push($requests, ...$this->requests($site, $m, $v, $hits[(int) $v['id']] ?? []));
            }
            // marked before they are sent: a visit is rather missing in Matomo than there twice
            $this->db->exec("UPDATE stat_visit SET matomo = 2 WHERE id IN ({$marks})", $ids);
            [$status, $body] = ($this->post ?? self::send(...))($m['url'] . '/matomo.php',
                (string) json_encode(['requests' => $requests, 'token_auth' => $token], JSON_UNESCAPED_SLASHES));
            $answer = json_decode($body, true);
            if ($status !== 200 || !is_array($answer) || ($answer['status'] ?? '') !== 'success') {
                if ($status !== 0) {   // it answered that it did not take them; after a silence nobody knows
                    $this->db->exec("UPDATE stat_visit SET matomo = 0 WHERE id IN ({$marks})", $ids);
                }
                error_log("ramonak: Matomo took no visits of {$site->key} ({$status})");
                continue;
            }
            $told += count($ids);
        }
        return $told;
    }

    /** @return list<string> the requests of Matomo's tracking API for one visit */
    private function requests(Site $site, array $m, array $visit, array $hits): array
    {
        $visitor = bin2hex(random_bytes(8));   // Matomo joins the pages of the visit by it, and nothing else
        $out = [];
        foreach ($hits as $h) {
            $q = ['idsite' => $m['site'], 'rec' => 1, 'apiv' => 1, 'cid' => $visitor, 'cip' => '0.0.0.0', 'ua' => '', 'cookie' => 0,
                'cdt' => (int) $h['at'], 'send_image' => 0];
            if ($visit['country'] !== '') {
                $q['country'] = strtolower((string) $visit['country']);
            }
            if ($m['dimension'] !== null) {
                $q['dimension' . $m['dimension']] = self::TOLD;
            }
            if ($h['kind'] === 'lead') {
                $q += ['e_c' => 'form', 'e_a' => 'sent', 'e_n' => (string) $h['detail'], 'url' => $site->url((string) $h['path'])];
            } elseif ($h['kind'] === 'search' && $h['detail'] !== '') {
                $q += ['search' => (string) $h['detail'], 'url' => $site->url((string) $h['path'])];
            } else {
                $q += ['url' => $site->url((string) $h['path'])];
            }
            if ($out === []) {
                $q += array_filter(['urlref' => $visit['referrer'] === '' ? '' : 'https://' . $visit['referrer'], '_rcn' => (string) $visit['campaign']], fn (string $x): bool => $x !== '');
            }
            $out[] = '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        }
        return $out;
    }

    /** @return array{int,string} */
    private static function send(string $url, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'Ramonak', CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, (string) $answer];
    }
}
