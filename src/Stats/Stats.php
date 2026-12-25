<?php
declare(strict_types=1);

namespace Ramonak\Stats;

use Ramonak\Db;
use Ramonak\OperationError;
use Ramonak\Site;

/**
 * The statistics of the sites: visits made from the web server's access log (Collect) or told by the pages of a site
 * themselves (Direct), what they add up to per day, and
 * the reports the operations stats.summary, stats.breakdown and stats.visits give agents and people. Configured in
 * shared/config.php under stats: log (the access log; none, no collecting), geoip (a MaxMind DB of countries), timezone
 * (of the days, UTC by default), keep_days (of visits and their requests, 400 by default; the sums of the days stay),
 * assets (paths of the sites' own styles and scripts, /assets/ by default), own (addresses of the hosting's own requests).
 */
final class Stats
{
    /** dimensions of a visit, summed per day, and their column */
    public const VISIT_DIMENSIONS = ['source' => 'source', 'source_name' => 'source_name', 'referrer' => 'referrer', 'campaign' => 'campaign',
        'country' => 'country', 'device' => 'device', 'os' => 'os', 'browser' => 'browser', 'lang' => 'lang', 'entry' => 'entry_page', 'exit' => 'last_page',
        'medium' => 'medium', 'term' => 'term', 'content' => 'content'];
    /** dimensions of requests: pages seen, searches of the site and those that found nothing, pages a form was sent from, what was clicked and on which page (name|path) */
    public const HIT_DIMENSIONS = ['page', 'search', 'search_empty', 'lead', 'click', 'click_page'];
    private const FIGURES = ['visits', 'pages', 'leads', 'bounces', 'seconds', 'converted', 'clicks'];
    public const SESSION = 1800;
    /** milliseconds from which an answer is slow */
    public const SLOW = 1000;
    /** the name of what is clicked: data-click of a template, or those clicks.js gives */
    public const CLICK = '/^[a-z0-9][a-z0-9_:-]{0,79}$/D';

    private \DateTimeZone $zone;

    /** @param array<string,mixed> $config */
    public function __construct(private Db $db, public readonly array $config, public readonly string $salt)
    {
        $this->zone = new \DateTimeZone((string) ($config['timezone'] ?? 'UTC'));
    }

    public function configured(): bool
    {
        return is_string($this->config['log'] ?? null) && $this->config['log'] !== '';
    }

    public function day(int $at): string
    {
        return (new \DateTimeImmutable('@' . $at))->setTimezone($this->zone)->format('Y-m-d');
    }

    public function touch(int $siteId, string $day): void
    {
        $exists = $this->db->value('SELECT 1 FROM stat_dirty WHERE site_id = ? AND day = ?', [$siteId, $day]);
        if ($exists === null) {
            $this->db->exec('INSERT INTO stat_dirty (site_id, day) VALUES (?, ?)', [$siteId, $day]);
        }
    }

    /** The sums of the days whose visits changed, made again from the visits. @return int days made */
    public function aggregate(): int
    {
        $dirty = $this->db->all('SELECT site_id, day FROM stat_dirty ORDER BY day');
        foreach ($dirty as $d) {
            $this->db->tx(function () use ($d): void {
                $this->sumDay((int) $d['site_id'], (string) $d['day']);
                $this->db->exec('DELETE FROM stat_dirty WHERE site_id = ? AND day = ?', [$d['site_id'], $d['day']]);
            });
        }
        return count($dirty);
    }

    private function sumDay(int $site, string $day): void
    {
        $this->db->exec('DELETE FROM stat_day WHERE site_id = ? AND day = ?', [$site, $day]);
        // a visit of requests to forms alone, with no page, is a robot's
        $visits = $this->db->all('SELECT * FROM stat_visit WHERE site_id = ? AND day = ? AND (pages > 0 OR leads > 0)', [$site, $day]);
        $sums = [];
        $add = function (string $dimension, string $value, array $figures) use (&$sums): void {
            $k = $dimension . "\n" . mb_substr($value, 0, 191);
            foreach (self::FIGURES as $f) {
                $sums[$k][$f] = ($sums[$k][$f] ?? 0) + ($figures[$f] ?? 0);
            }
        };
        $byId = array_column($visits, null, 'id');
        $hits = $clicks = [];
        foreach (array_chunk(array_map('intval', array_keys($byId)), 500) as $ids) {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            array_push($hits, ...$this->db->all("SELECT visit_id, kind, path, detail, vain FROM stat_hit WHERE visit_id IN ({$marks}) AND kind IN ('page', 'search', 'lead') ORDER BY at", $ids));
            array_push($clicks, ...$this->db->all("SELECT visit_id, name, path FROM stat_click WHERE visit_id IN ({$marks})", $ids));
        }
        $clicked = array_count_values(array_column($clicks, 'visit_id'));
        foreach ($byId as $id => $v) {
            $n = $clicked[$id] ?? 0;
            // one page and gone; not where the visitor sent a form or touched a contact on it
            $byId[$id]['bounce'] = (int) $v['pages'] <= 1 && (int) $v['leads'] === 0 && $n === 0 ? 1 : 0;
            $figures = ['visits' => 1, 'pages' => (int) $v['pages'], 'leads' => (int) $v['leads'], 'bounces' => $byId[$id]['bounce'],
                'seconds' => (int) $v['ended_at'] - (int) $v['started_at'], 'converted' => (int) $v['leads'] > 0 ? 1 : 0, 'clicks' => $n];
            $add('', '', $figures);
            foreach (self::VISIT_DIMENSIONS as $dimension => $column) {
                $add($dimension, $dimension === 'source_name' ? $v['source'] . ($v['source_name'] !== '' ? '|' . $v['source_name'] : '') : (string) $v[$column], $figures);
            }
        }
        // a visit counts once for each value: the page it saw, the phrase it searched, the name it clicked
        $seen = [];
        $of = function (string $dimension, string $value, int $id, array $figures) use (&$seen, $add, $byId): void {
            $first = !isset($seen[$dimension][$value][$id]);
            $seen[$dimension][$value][$id] = true;
            $add($dimension, $value, $figures + ($first ? ['visits' => 1, 'converted' => (int) $byId[$id]['leads'] > 0 ? 1 : 0,
                'bounces' => $dimension === 'page' ? $byId[$id]['bounce'] : 0] : []));
        };
        foreach ($hits as $h) {
            $id = (int) $h['visit_id'];
            match ($h['kind']) {
                'page' => $of('page', (string) $h['path'], $id, ['pages' => 1]),
                'search' => $of('search', (string) $h['detail'], $id, ['pages' => 1]),
                default => $of('lead', (string) $h['path'], $id, ['leads' => 1]),
            };
            if ((int) $h['vain'] === 1) {
                $of('search_empty', (string) $h['detail'], $id, ['pages' => 1]);
            }
        }
        foreach ($clicks as $c) {
            $of('click', (string) $c['name'], (int) $c['visit_id'], ['clicks' => 1]);
            $of('click_page', $c['name'] . '|' . $c['path'], (int) $c['visit_id'], ['clicks' => 1]);
        }
        $columns = implode(', ', self::FIGURES);
        $plus = implode(', ', array_map(fn ($f) => "{$f} = {$f} + ?", self::FIGURES));
        foreach ($sums as $k => $figures) {
            [$dimension, $value] = explode("\n", $k, 2);
            $figures = array_values($figures);
            // MariaDB takes Дом and дом, or e and é, for one value: the second is added to the first
            if ($this->db->value('SELECT 1 FROM stat_day WHERE site_id = ? AND day = ? AND dimension = ? AND value = ?', [$site, $day, $dimension, $value])) {
                $this->db->exec("UPDATE stat_day SET {$plus} WHERE site_id = ? AND day = ? AND dimension = ? AND value = ?", [...$figures, $site, $day, $dimension, $value]);
                continue;
            }
            $this->db->exec("INSERT INTO stat_day (site_id, day, dimension, value, {$columns}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [$site, $day, $dimension, $value, ...$figures]);
        }
    }

    /** Visits older than keep_days are removed with their requests; the sums of their days stay. @return int visits removed */
    public function expire(): int
    {
        $before = $this->db->now() - 86400 * max(31, (int) ($this->config['keep_days'] ?? 400));
        $removed = 0;
        while (($ids = array_map('intval', array_column($this->db->all('SELECT id FROM stat_visit WHERE ended_at < ? ORDER BY id LIMIT 500', [$before]), 'id'))) !== []) {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            $this->db->tx(function () use ($ids, $marks): void {
                $this->db->exec("DELETE FROM stat_hit WHERE visit_id IN ({$marks})", $ids);
                $this->db->exec("DELETE FROM stat_click WHERE visit_id IN ({$marks})", $ids);
                $this->db->exec("DELETE FROM stat_visit WHERE id IN ({$marks})", $ids);
            });
            $removed += count($ids);
        }
        $this->db->exec('DELETE FROM stat_robot WHERE day < ?', [$this->day($before)]);
        $this->db->exec('DELETE FROM stat_health WHERE day < ?', [$this->day($before)]);
        $this->db->exec('DELETE FROM stat_nothing WHERE at < ?', [$this->db->now() - 2 * 86400]);
        return $removed;
    }

    /** The site's search answered a phrase with nothing; whether a person asked, the access log tells later (foundNothing). */
    public function searchedInVain(Site $site, string $query): void
    {
        $phrase = Classify::mask($query);
        if ($phrase === '' || (!$this->configured() && !Direct::declared($site))) {
            return;
        }
        $now = $this->db->now();
        if ($this->db->value('SELECT 1 FROM stat_nothing WHERE site_id = ? AND phrase = ?', [$site->id, $phrase])) {
            $this->db->exec('UPDATE stat_nothing SET at = ? WHERE site_id = ? AND phrase = ?', [$now, $site->id, $phrase]);
            return;
        }
        try {
            $this->db->exec('INSERT INTO stat_nothing (site_id, phrase, at) VALUES (?, ?, ?)', [$site->id, $phrase, $now]);
        } catch (\PDOException) {
            // the same phrase asked at the same moment has written it
        }
    }

    /** Whether the search of a request at $at for a masked phrase found nothing. */
    public function foundNothing(Site $site, string $phrase, int $at): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM stat_nothing WHERE site_id = ? AND phrase = ? AND at >= ?', [$site->id, $phrase, $at - 5]);
    }

    /** A held form entry released: the request that sent it becomes a lead of its visit, on the day it was sent. */
    public function released(Site $site, int $entry): void
    {
        foreach ($this->db->all("SELECT h.id, h.visit_id, v.day FROM stat_hit h JOIN stat_visit v ON v.id = h.visit_id
            WHERE h.entry_id = ? AND h.kind = 'held' AND v.site_id = ?", [$entry, $site->id]) as $h) {
            $this->db->exec("UPDATE stat_hit SET kind = 'lead' WHERE id = ?", [$h['id']]);
            $this->db->exec('UPDATE stat_visit SET leads = leads + 1 WHERE id = ?', [$h['visit_id']]);
            $this->touch($site->id, (string) $h['day']);
        }
    }

    /** Held entries found to be spam: their requests are no longer kept. */
    public function discarded(Site $site, array $entries): void
    {
        foreach ($entries as $entry) {
            $this->db->exec("DELETE FROM stat_hit WHERE entry_id = ? AND kind = 'held' AND visit_id IN (SELECT id FROM stat_visit WHERE site_id = ?)", [(int) $entry, $site->id]);
        }
    }

    /** Entries removed (form.delete): a lead stays a lead, no longer tied to the entry. */
    public function detached(Site $site, array $entries): void
    {
        foreach ($entries as $entry) {
            $this->db->exec("DELETE FROM stat_hit WHERE entry_id = ? AND kind = 'held' AND visit_id IN (SELECT id FROM stat_visit WHERE site_id = ?)", [(int) $entry, $site->id]);
            $this->db->exec('UPDATE stat_hit SET entry_id = NULL WHERE entry_id = ? AND visit_id IN (SELECT id FROM stat_visit WHERE site_id = ?)', [(int) $entry, $site->id]);
        }
    }

    public function zone(): \DateTimeZone
    {
        return $this->zone;
    }

    /** @return array{0:string,1:string} the days of a report, from and to, the last 30 by default */
    public function period(array $input): array
    {
        $to = (string) ($input['to'] ?? $this->day($this->db->now()));
        $from = (string) ($input['from'] ?? (new \DateTimeImmutable($to))->modify('-29 days')->format('Y-m-d'));
        foreach ([$from, $to] as $d) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) || \DateTimeImmutable::createFromFormat('!Y-m-d', $d) === false) {
                throw new OperationError('input_invalid', 'A day is written YYYY-MM-DD');
            }
        }
        if ($from > $to) {
            throw new OperationError('input_invalid', 'from is after to');
        }
        return [$from, $to];
    }

    private static function figures(array $r): array
    {
        $visits = (int) $r['visits'];
        return ['visits' => $visits, 'pages' => (int) $r['pages'], 'leads' => (int) $r['leads'],
            'bounce_rate' => $visits > 0 ? round((int) $r['bounces'] / $visits, 3) : 0.0,
            'average_seconds' => $visits > 0 ? (int) round((int) $r['seconds'] / $visits) : 0,
            'lead_rate' => $visits > 0 ? round((int) $r['converted'] / $visits, 3) : 0.0, 'clicks' => (int) $r['clicks']];
    }

    /** The totals of a period and of each of its days, and the visits of the last 24 hours by hour. */
    public function summary(Site $site, array $input): array
    {
        $this->aggregate();
        [$from, $to] = $this->period($input);
        $rows = $this->db->all("SELECT day, visits, pages, leads, bounces, seconds, converted, clicks FROM stat_day WHERE site_id = ? AND dimension = '' AND day BETWEEN ? AND ? ORDER BY day",
            [$site->id, $from, $to]);
        $byDay = array_column($rows, null, 'day');
        $none = $total = array_fill_keys(self::FIGURES, 0);
        $days = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $r = $byDay[$d->format('Y-m-d')] ?? $none;
            foreach ($total as $k => $v) {
                $total[$k] = $v + (int) $r[$k];
            }
            $days[] = ['day' => $d->format('Y-m-d')] + self::figures($r);
        }
        $since = $this->db->now() - 86400;
        $hours = [];
        foreach ($this->db->all('SELECT started_at FROM stat_visit WHERE site_id = ? AND started_at >= ? AND (pages > 0 OR leads > 0)', [$site->id, $since]) as $v) {
            $h = (new \DateTimeImmutable('@' . (int) $v['started_at']))->setTimezone($this->zone)->format('Y-m-d H:00');
            $hours[$h] = ($hours[$h] ?? 0) + 1;
        }
        ksort($hours);
        return ['from' => $from, 'to' => $to, 'timezone' => $this->zone->getName(), 'total' => self::figures($total), 'days' => $days,
            'last_24_hours' => array_map(fn ($h, $n) => ['hour' => $h, 'visits' => $n], array_keys($hours), $hours)];
    }

    /** A period's visits, pages and leads by one dimension, the most visited first. */
    public function breakdown(Site $site, array $input): array
    {
        $this->aggregate();
        $dimension = (string) ($input['dimension'] ?? '');
        if (!isset(self::VISIT_DIMENSIONS[$dimension]) && !in_array($dimension, self::HIT_DIMENSIONS, true)) {
            throw new OperationError('input_invalid', 'dimension is one of ' . implode(', ', [...array_keys(self::VISIT_DIMENSIONS), ...self::HIT_DIMENSIONS]));
        }
        [$from, $to] = $this->period($input);
        $limit = max(1, min(1000, (int) ($input['limit'] ?? 100)));
        $order = match ($dimension) { 'lead' => 'leads', 'page' => 'pages', 'click', 'click_page' => 'clicks', default => 'visits' };
        $rows = $this->db->all("SELECT value, SUM(visits) AS visits, SUM(pages) AS pages, SUM(leads) AS leads, SUM(bounces) AS bounces, SUM(seconds) AS seconds,
            SUM(converted) AS converted, SUM(clicks) AS clicks
            FROM stat_day WHERE site_id = ? AND dimension = ? AND day BETWEEN ? AND ? GROUP BY value ORDER BY SUM({$order}) DESC, value LIMIT {$limit}",
            [$site->id, $dimension, $from, $to]);
        return ['from' => $from, 'to' => $to, 'dimension' => $dimension,
            'rows' => array_map(fn ($r) => ['value' => (string) $r['value']] + self::figures($r), $rows)];
    }

    /**
     * What a search engine reports of the site's phrases for some days (the frame's Klucnik brings it from Google Search
     * Console and Yandex Webmaster): {engine, from, to, rows: [{day, phrase, page?, impressions, clicks, position}]}. The rows
     * of those days of that engine replace what was kept for them, as an engine revises its last days.
     */
    public function phrasesPut(Site $site, array $input): array
    {
        $engine = (string) ($input['engine'] ?? '');
        if (!preg_match('/^[a-z]{2,16}$/D', $engine)) {
            throw new OperationError('input_invalid', 'engine is the name of a search engine, such as google or yandex');
        }
        if (!isset($input['from'], $input['to']) || !is_array($input['rows'] ?? null) || count($input['rows']) > 50000) {
            throw new OperationError('input_invalid', 'phrases_put needs from, to and rows (a list of at most 50000)');
        }
        [$from, $to] = $this->period(['from' => (string) $input['from'], 'to' => (string) $input['to']]);
        $kept = [];
        foreach ($input['rows'] as $r) {
            $day = (string) ($r['day'] ?? '');
            $phrase = mb_substr(trim(mb_strtolower((string) ($r['phrase'] ?? ''))), 0, 191);
            if ($phrase === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || $day < $from || $day > $to) {
                continue;
            }
            $page = (string) ($r['page'] ?? '');
            $page = str_starts_with($page, '/') ? mb_substr($page, 0, 191) : '';
            $shown = max(0, (int) ($r['impressions'] ?? 0));
            $weight = max(1, $shown);
            $k = $day . "\n" . $phrase . "\n" . $page;
            $s = $kept[$k] ?? [0, 0, 0.0, 0];
            $kept[$k] = [$s[0] + $shown, $s[1] + max(0, (int) ($r['clicks'] ?? 0)), $s[2] + (float) ($r['position'] ?? 0) * $weight, $s[3] + $weight];
        }
        $this->db->tx(function () use ($site, $engine, $from, $to, $kept): void {
            $this->db->exec('DELETE FROM stat_phrase WHERE site_id = ? AND engine = ? AND day BETWEEN ? AND ?', [$site->id, $engine, $from, $to]);
            foreach ($kept as $k => [$shown, $clicks, $positions, $weight]) {
                [$day, $phrase, $page] = explode("\n", $k, 3);
                $this->db->exec('INSERT INTO stat_phrase (site_id, day, engine, phrase, page, impressions, clicks, position) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$site->id, $day, $engine, $phrase, $page, $shown, $clicks, round($positions / $weight, 2)]);
            }
        });
        return ['engine' => $engine, 'from' => $from, 'to' => $to, 'kept' => count($kept)];
    }

    /**
     * The phrases of a period, the most clicked first (by: page, the pages they led to), each with its clicks, impressions,
     * click rate, average position weighted by impressions, its engines and the page (or phrase) most shown with it; latest:
     * the last day each engine has reported.
     */
    public function phrases(Site $site, array $input): array
    {
        [$from, $to] = $this->period($input);
        $by = ($input['by'] ?? 'phrase') === 'page' ? 'page' : 'phrase';
        $limit = max(1, min(1000, (int) ($input['limit'] ?? 100)));
        $engine = is_string($input['engine'] ?? null) ? $input['engine'] : null;
        $raw = $this->db->all('SELECT phrase, page, engine, SUM(impressions) AS shown, SUM(clicks) AS clicks,
            SUM(position * (CASE WHEN impressions > 0 THEN impressions ELSE 1 END)) AS positions, SUM(CASE WHEN impressions > 0 THEN impressions ELSE 1 END) AS weight
            FROM stat_phrase WHERE site_id = ? AND day BETWEEN ? AND ?' . ($engine !== null ? ' AND engine = ?' : '') . ' GROUP BY phrase, page, engine',
            [$site->id, $from, $to, ...($engine !== null ? [$engine] : [])]);
        $rows = [];
        foreach ($raw as $r) {
            $key = (string) ($by === 'page' ? $r['page'] : $r['phrase']);
            $other = (string) ($by === 'page' ? $r['phrase'] : $r['page']);
            if ($key === '') {
                continue;
            }
            $o = $rows[$key] ?? ['value' => $key, 'impressions' => 0, 'clicks' => 0, 'positions' => 0.0, 'weight' => 0, 'engines' => [], 'others' => []];
            $o['impressions'] += (int) $r['shown'];
            $o['clicks'] += (int) $r['clicks'];
            $o['positions'] += (float) $r['positions'];
            $o['weight'] += (int) $r['weight'];
            $o['engines'][(string) $r['engine']] = true;
            if ($other !== '') {
                $o['others'][$other] = ($o['others'][$other] ?? 0) + (int) $r['shown'];
            }
            $rows[$key] = $o;
        }
        $out = [];
        foreach ($rows as $o) {
            arsort($o['others']);
            $engines = array_keys($o['engines']);
            sort($engines);
            $out[] = ['value' => $o['value'], 'impressions' => $o['impressions'], 'clicks' => $o['clicks'],
                'ctr' => $o['impressions'] > 0 ? round($o['clicks'] / $o['impressions'], 3) : 0.0,
                'position' => $o['weight'] > 0 ? round($o['positions'] / $o['weight'], 1) : 0.0, 'engines' => $engines,
                'top' => (string) (array_key_first($o['others']) ?? '')];
        }
        usort($out, fn ($a, $b) => [$b['clicks'], $b['impressions'], $a['value']] <=> [$a['clicks'], $a['impressions'], $b['value']]);
        $latest = array_column($this->db->all('SELECT engine, MAX(day) AS day FROM stat_phrase WHERE site_id = ? GROUP BY engine ORDER BY engine', [$site->id]), 'day', 'engine');
        return ['from' => $from, 'to' => $to, 'by' => $by, 'latest' => $latest, 'rows' => array_slice($out, 0, $limit)];
    }

    /** What the robots of AI services read in a period: each robot with its pages, and the pages most read with their robots. */
    public function robots(Site $site, array $input): array
    {
        [$from, $to] = $this->period($input);
        $limit = max(1, min(1000, (int) ($input['limit'] ?? 100)));
        $robots = $pages = [];
        foreach ($this->db->all('SELECT robot, path, SUM(times) AS times, MAX(day) AS last FROM stat_robot WHERE site_id = ? AND day BETWEEN ? AND ? GROUP BY robot, path',
            [$site->id, $from, $to]) as $r) {
            $robot = $robots[$r['robot']] ?? ['robot' => (string) $r['robot'], 'purpose' => Classify::aiPurpose((string) $r['robot']), 'requests' => 0, 'pages' => 0, 'last_day' => ''];
            $robots[$r['robot']] = ['requests' => $robot['requests'] + (int) $r['times'], 'pages' => $robot['pages'] + 1, 'last_day' => max($robot['last_day'], (string) $r['last'])] + $robot;
            $page = $pages[$r['path']] ?? ['path' => (string) $r['path'], 'requests' => 0, 'robots' => []];
            $pages[$r['path']] = ['requests' => $page['requests'] + (int) $r['times'], 'robots' => [...$page['robots'], (string) $r['robot']]] + $page;
        }
        usort($robots, fn ($a, $b) => [$b['requests'], $a['robot']] <=> [$a['requests'], $b['robot']]);
        usort($pages, fn ($a, $b) => [$b['requests'], $a['path']] <=> [$a['requests'], $b['path']]);
        return ['from' => $from, 'to' => $to, 'robots' => $robots, 'pages' => array_slice($pages, 0, $limit)];
    }

    /**
     * How the site answered in a period, people and robots alike: its slowest pages by their average time (where the access
     * log tells the time, which includes sending the page to a slow visitor), and the addresses that answered an error of 500 or above.
     */
    public function health(Site $site, array $input): array
    {
        [$from, $to] = $this->period($input);
        $limit = max(1, min(1000, (int) ($input['limit'] ?? 100)));
        $of = [$site->id, $from, $to];
        $slowest = $this->db->all("SELECT path, SUM(timed) AS timed, SUM(ms) AS ms, MAX(max_ms) AS max_ms, SUM(slow) AS slow FROM stat_health
            WHERE site_id = ? AND day BETWEEN ? AND ? AND timed > 0 GROUP BY path ORDER BY SUM(ms) * 1.0 / SUM(timed) DESC, path LIMIT {$limit}", $of);
        $errors = $this->db->all('SELECT path, errors, error_at, error_status FROM stat_health WHERE site_id = ? AND day BETWEEN ? AND ? AND errors > 0 ORDER BY error_at DESC', $of);
        $failed = [];
        foreach ($errors as $e) {
            $failed[$e['path']] ??= ['path' => (string) $e['path'], 'errors' => 0, 'last_at' => (int) $e['error_at'], 'last_status' => (int) $e['error_status']];
            $failed[$e['path']]['errors'] += (int) $e['errors'];
        }
        $all = $this->db->one('SELECT SUM(timed) AS timed, SUM(ms) AS ms, SUM(slow) AS slow, SUM(errors) AS errors FROM stat_health WHERE site_id = ? AND day BETWEEN ? AND ?', $of) ?? [];
        $timed = (int) ($all['timed'] ?? 0);
        return ['from' => $from, 'to' => $to, 'slow_ms' => self::SLOW,
            'total' => ['timed' => $timed, 'average_ms' => $timed > 0 ? (int) round((int) $all['ms'] / $timed) : null, 'slow' => (int) ($all['slow'] ?? 0), 'errors' => (int) ($all['errors'] ?? 0)],
            'slowest' => array_map(fn ($r) => ['path' => (string) $r['path'], 'requests' => (int) $r['timed'], 'average_ms' => (int) round((int) $r['ms'] / (int) $r['timed']),
                'max_ms' => (int) $r['max_ms'], 'slow' => (int) $r['slow']], $slowest),
            'errors' => array_slice(array_values($failed), 0, $limit)];
    }

    /** The journal of visits, the latest first, each with its requests; before: the id of the last visit of the previous page. */
    public function visits(Site $site, array $input): array
    {
        [$from, $to] = $this->period($input + ['from' => '2000-01-01']);
        $limit = max(1, min(200, (int) ($input['limit'] ?? 50)));
        $before = (int) ($input['before'] ?? 0);
        $visits = $this->db->all('SELECT * FROM stat_visit WHERE site_id = ? AND day BETWEEN ? AND ? AND (pages > 0 OR leads > 0)'
            . ($before > 0 ? ' AND id < ?' : '') . " ORDER BY id DESC LIMIT {$limit}", [$site->id, $from, $to, ...($before > 0 ? [$before] : [])]);
        $out = [];
        foreach ($visits as $v) {
            $hits = $this->db->all("SELECT at, kind, path, detail, acquisition, vain FROM stat_hit WHERE visit_id = ? AND kind <> 'held' ORDER BY at, id", [$v['id']]);
            foreach ($this->db->all('SELECT at, name, path FROM stat_click WHERE visit_id = ? ORDER BY at, id', [$v['id']]) as $c) {
                $hits[] = ['at' => $c['at'], 'kind' => 'click', 'path' => $c['path'], 'detail' => $c['name'], 'acquisition' => null, 'vain' => 0];
            }
            usort($hits, fn ($a, $b) => (int) $a['at'] <=> (int) $b['at']);
            $out[] = ['id' => (int) $v['id'], 'started_at' => (int) $v['started_at'], 'ended_at' => (int) $v['ended_at'], 'pages' => (int) $v['pages'],
                'leads' => (int) $v['leads'], 'lang' => $v['lang'], 'source' => $v['source'], 'source_name' => $v['source_name'], 'referrer' => $v['referrer'],
                'campaign' => $v['campaign'], 'medium' => $v['medium'], 'term' => $v['term'], 'content' => $v['content'],
                'country' => $v['country'], 'device' => $v['device'], 'os' => $v['os'], 'browser' => $v['browser'],
                'acquisition' => json_decode((string) ($v['acquisition'] ?? ''), true) ?: null,
                'requests' => array_map(fn ($h) => ['at' => (int) $h['at'], 'kind' => $h['kind'], 'path' => $h['path']] + ($h['detail'] !== '' ? ['detail' => $h['detail']] : []) + ((int) $h['vain'] === 1 ? ['found' => 0] : [])
                    + ($h['acquisition'] !== null ? ['acquisition' => json_decode((string) $h['acquisition'], true)] : []), $hits)];
        }
        return ['visits' => $out, 'more' => count($visits) === $limit ? ['before' => (int) end($visits)['id']] : null];
    }
}
