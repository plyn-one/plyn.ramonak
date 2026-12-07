<?php
declare(strict_types=1);

namespace Ramonak\Stats;

use Ramonak\Db;
use Ramonak\OperationError;
use Ramonak\Site;

/**
 * The statistics of the sites: visits made from the web server's access log (Collect), what they add up to per day, and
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
    /** dimensions of requests: pages seen, searches of the site, pages a form was sent from */
    public const HIT_DIMENSIONS = ['page', 'search', 'lead'];
    public const SESSION = 1800;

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
        $add = function (string $dimension, string $value, int $visits, int $pages, int $leads, int $bounces, int $seconds) use (&$sums): void {
            $k = $dimension . "\n" . mb_substr($value, 0, 191);
            $s = $sums[$k] ?? [0, 0, 0, 0, 0];
            $sums[$k] = [$s[0] + $visits, $s[1] + $pages, $s[2] + $leads, $s[3] + $bounces, $s[4] + $seconds];
        };
        $byId = [];
        foreach ($visits as $v) {
            $byId[(int) $v['id']] = $v;
            $seconds = (int) $v['ended_at'] - (int) $v['started_at'];
            $bounce = (int) $v['pages'] <= 1 ? 1 : 0;
            $add('', '', 1, (int) $v['pages'], (int) $v['leads'], $bounce, $seconds);
            foreach (self::VISIT_DIMENSIONS as $dimension => $column) {
                $value = $dimension === 'source_name' ? $v['source'] . ($v['source_name'] !== '' ? '|' . $v['source_name'] : '') : (string) $v[$column];
                $add($dimension, $value, 1, (int) $v['pages'], (int) $v['leads'], $bounce, $seconds);
            }
        }
        foreach (array_chunk(array_keys($byId), 500) as $ids) {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            $seen = [];
            foreach ($this->db->all("SELECT visit_id, kind, path, detail FROM stat_hit WHERE visit_id IN ({$marks}) AND kind IN ('page', 'search', 'lead') ORDER BY at", $ids) as $h) {
                $v = $byId[(int) $h['visit_id']];
                [$dimension, $value] = match ($h['kind']) { 'page' => ['page', $h['path']], 'search' => ['search', $h['detail']], default => ['lead', $h['path']] };
                $first = !isset($seen[$dimension][$value][$h['visit_id']]);
                $seen[$dimension][$value][$h['visit_id']] = true;
                $add($dimension, (string) $value, $first ? 1 : 0, $h['kind'] === 'lead' ? 0 : 1, $h['kind'] === 'lead' ? 1 : 0,
                    $first && $h['kind'] === 'page' && (int) $v['pages'] <= 1 ? 1 : 0, 0);
            }
        }
        foreach ($sums as $k => [$visits, $pages, $leads, $bounces, $seconds]) {
            [$dimension, $value] = explode("\n", $k, 2);
            $this->db->exec('INSERT INTO stat_day (site_id, day, dimension, value, visits, pages, leads, bounces, seconds) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$site, $day, $dimension, $value, $visits, $pages, $leads, $bounces, $seconds]);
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
                $this->db->exec("DELETE FROM stat_visit WHERE id IN ({$marks})", $ids);
            });
            $removed += count($ids);
        }
        return $removed;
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
            'average_seconds' => $visits > 0 ? (int) round((int) $r['seconds'] / $visits) : 0];
    }

    /** The totals of a period and of each of its days, and the visits of the last 24 hours by hour. */
    public function summary(Site $site, array $input): array
    {
        $this->aggregate();
        [$from, $to] = $this->period($input);
        $rows = $this->db->all("SELECT day, visits, pages, leads, bounces, seconds FROM stat_day WHERE site_id = ? AND dimension = '' AND day BETWEEN ? AND ? ORDER BY day",
            [$site->id, $from, $to]);
        $byDay = array_column($rows, null, 'day');
        $total = ['visits' => 0, 'pages' => 0, 'leads' => 0, 'bounces' => 0, 'seconds' => 0];
        $days = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $r = $byDay[$d->format('Y-m-d')] ?? ['visits' => 0, 'pages' => 0, 'leads' => 0, 'bounces' => 0, 'seconds' => 0];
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
        $order = $dimension === 'lead' ? 'leads' : ($dimension === 'page' ? 'pages' : 'visits');
        $rows = $this->db->all("SELECT value, SUM(visits) AS visits, SUM(pages) AS pages, SUM(leads) AS leads, SUM(bounces) AS bounces, SUM(seconds) AS seconds
            FROM stat_day WHERE site_id = ? AND dimension = ? AND day BETWEEN ? AND ? GROUP BY value ORDER BY SUM({$order}) DESC, value LIMIT {$limit}",
            [$site->id, $dimension, $from, $to]);
        return ['from' => $from, 'to' => $to, 'dimension' => $dimension,
            'rows' => array_map(fn ($r) => ['value' => (string) $r['value']] + self::figures($r), $rows)];
    }

    /**
     * What a search engine reports of the site's phrases for some days (the frame's Klučnik brings it from Google Search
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
            $hits = $this->db->all("SELECT at, kind, path, detail, acquisition FROM stat_hit WHERE visit_id = ? AND kind <> 'held' ORDER BY at, id", [$v['id']]);
            $out[] = ['id' => (int) $v['id'], 'started_at' => (int) $v['started_at'], 'ended_at' => (int) $v['ended_at'], 'pages' => (int) $v['pages'],
                'leads' => (int) $v['leads'], 'lang' => $v['lang'], 'source' => $v['source'], 'source_name' => $v['source_name'], 'referrer' => $v['referrer'],
                'campaign' => $v['campaign'], 'medium' => $v['medium'], 'term' => $v['term'], 'content' => $v['content'],
                'country' => $v['country'], 'device' => $v['device'], 'os' => $v['os'], 'browser' => $v['browser'],
                'acquisition' => json_decode((string) ($v['acquisition'] ?? ''), true) ?: null,
                'requests' => array_map(fn ($h) => ['at' => (int) $h['at'], 'kind' => $h['kind'], 'path' => $h['path']] + ($h['detail'] !== '' ? ['detail' => $h['detail']] : [])
                    + ($h['acquisition'] !== null ? ['acquisition' => json_decode((string) $h['acquisition'], true)] : []), $hits)];
        }
        return ['visits' => $out, 'more' => count($visits) === $limit ? ['before' => (int) end($visits)['id']] : null];
    }
}
