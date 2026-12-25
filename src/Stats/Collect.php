<?php
declare(strict_types=1);

namespace Ramonak\Stats;

use Ramonak\Db;
use Ramonak\Search\Index;
use Ramonak\Site;
use Ramonak\Sites;

/**
 * Visits from the web server's access log (JSON lines of Caddy: ts, status, request{client_ip, method, host, uri,
 * headers}, or user_agent beside a request without headers; or the common lines of Apache and others, the host first: self::COMMON), read on from where the last run stopped, a log rotated meanwhile finished first. A request counts when it
 * is a page of a site, sent whole (200, or 304 to a browser that has it), to a browser that says its language
 * (Accept-Language, which browsers send and most robots do not) or loads the site's own styles and scripts within a minute,
 * and does not name itself a robot. A form sent (POST, answered 303) counts when the site kept what it sent: as a lead,
 * or held while the engine doubts it. Requests of one browser at one address with less than half an hour between them
 * are one visit.
 */
final class Collect
{
    /** seconds a line waits before it is taken, so the styles its page loads are read with it */
    public const LAG = 120;
    /** bytes one run reads at most; the next goes on */
    public const MAX_BYTES = 50 * 1024 * 1024;
    /** what is not a page, a feed or a sitemap when it answers 404: files of the look, and what scanners try */
    private const NOT_MISSING = '~/\.|\.(php\d?|env|bak|old|orig|save|swp|sql|zip|gz|tar|tgz|7z|rar|ya?ml|ini|log|cfg|conf|json|js|mjs|map|css|png|jpe?g|gif|svg|ico|webp|avif|woff2?|ttf|otf|eot|txt|pdf|mp4|webm|mp3)$|(^|/)(wp-|wordpress|phpmyadmin|cgi-bin|actuator)~i';
    private const NOT_PAGES = '~\.(css|js|mjs|map|png|jpe?g|gif|svg|ico|webp|avif|woff2?|ttf|otf|eot|xml|txt|json|webmanifest|pdf|zip|mp4|webm|mp3)$~i';

    /** the host, where it is logged (else config stats.host), then ip - - [time] "method uri protocol" status size "referer" "agent", then the protocol and the seconds it took, and Accept-Language in quotes, where they are logged */
    private const COMMON = '~^(?:(\S+) )?(\S+) \S+ \S+ \[([^]]+)\] "([A-Z]+) ([^"]*) HTTP/[\d.]+" (\d{3}) \S+ "([^"]*)" "([^"]*)"(?: [a-z]+)?(?: (\d+\.\d+))?(?:[^"]*"([^"]*)")?~';

    private ?GeoIp $geo;
    /** @var array<string,?Site> */
    private array $hosts = [];
    /** @var array<string,array<string,int>> what one read adds up of pages' times and errors, by site, day and path */
    private array $health = [];
    /** @var array<string,int> and of pages read by the robots of AI services, by site, day, robot and path */
    private array $robots = [];
    private int $now;

    public function __construct(private Db $db, private Sites $sites, private Stats $stats)
    {
        $this->geo = GeoIp::open((string) ($stats->config['geoip'] ?? ''));
    }

    /** @return array{lines:int,visits:int,requests:int,days:int} what this run took */
    public function run(int $maxBytes = self::MAX_BYTES): array
    {
        $this->now = $this->db->now();
        $log = (string) $this->stats->config['log'];
        $taken = ['lines' => 0, 'visits' => 0, 'requests' => 0, 'days' => 0];
        if (str_contains($log, '*')) {
            return $this->dated($log, $maxBytes, $taken);
        }
        $stat = @stat($log);
        if ($stat === false) {
            return $taken;
        }
        $state = $this->db->one('SELECT inode, position FROM stat_reader WHERE log = ?', [$log]);
        $files = [];
        if ($state === null) {
            // the first run takes what the hosting still keeps: the rotated logs, oldest first, then the current one
            $rotated = glob(dirname($log) . '/' . pathinfo($log, PATHINFO_FILENAME) . '-*') ?: [];
            usort($rotated, fn ($a, $b) => filemtime($a) <=> filemtime($b));
            foreach ($rotated as $f) {
                $files[] = [$f, 0, false];
            }
            $files[] = [$log, 0, true];
        } elseif ((int) $state['inode'] !== (int) $stat['ino']) {
            // rotated since: the rest of the file read last, found by its inode, then the new one from its start
            foreach (glob(dirname($log) . '/' . pathinfo($log, PATHINFO_FILENAME) . '-*') ?: [] as $f) {
                if ((int) @fileinode($f) === (int) $state['inode']) {
                    $files[] = [$f, (int) $state['position'], false];
                }
            }
            $files[] = [$log, 0, true];
        } else {
            $files[] = [$log, (int) $state['position'] <= $stat['size'] ? (int) $state['position'] : 0, true];
        }
        foreach ($files as [$file, $from, $current]) {
            // where the reading stopped is kept with the visits it made, so a run that fails takes nothing twice
            $counts = $this->read($file, $from, $current, $maxBytes, fn (int $position) => $this->keep($log, (int) $stat['ino'], $position));
            foreach ($counts as $k => $n) {
                $taken[$k] += $n;
            }
        }
        return $taken;
    }

    /**
     * A log of a new file each day, whose names sort by their date (config: .../http/*\/http-*.log): each from where the
     * reading stopped to the newest. The next begins once the one before has had no line for LAG seconds, so its last
     * lines are taken too.
     * @param array{lines:int,visits:int,requests:int,days:int} $taken
     * @return array{lines:int,visits:int,requests:int,days:int}
     */
    private function dated(string $log, int $maxBytes, array $taken): array
    {
        clearstatcache();
        $files = glob($log) ?: [];
        sort($files);
        $from = 0;
        $state = $this->db->one('SELECT inode, position, updated_at FROM stat_reader WHERE log = ?', [$log]);
        if ($state !== null) {
            $at = array_search((int) $state['inode'], array_map(fn ($f) => (int) @fileinode($f), $files), true);
            if ($at !== false) {
                $files = array_slice($files, $at);
                $from = (int) $state['position'];
            } else {
                // the hosting has removed the file read last
                $files = array_values(array_filter($files, fn ($f) => (int) @filemtime($f) >= (int) $state['updated_at']));
            }
        }
        foreach ($files as $i => $file) {
            $inode = (int) @fileinode($file);
            foreach ($this->read($file, $from, true, $maxBytes, fn (int $position) => $this->keep($log, $inode, $position)) as $k => $n) {
                $taken[$k] += $n;
            }
            if ((int) @filesize($file) > $from + $maxBytes || (int) @filemtime($file) > $this->now - self::LAG) {
                break;
            }
            $from = 0;
        }
        return $taken;
    }

    private function keep(string $log, int $inode, int $position): void
    {
        $this->db->exec('DELETE FROM stat_reader WHERE log = ?', [$log]);
        $this->db->exec('INSERT INTO stat_reader (log, inode, position, updated_at) VALUES (?, ?, ?, ?)', [$log, $inode, $position, $this->now]);
    }

    /** @return array<string,mixed>|null a line in the shape of Caddy's */
    private function common(string $raw): ?array
    {
        if (!preg_match(self::COMMON, $raw, $m)) {
            return null;
        }
        $headers = array_filter(['Referer' => $m[7], 'User-Agent' => $m[8], 'Accept-Language' => $m[10] ?? '-'], fn ($v) => $v !== '-' && $v !== '');
        return ['ts' => $m[3], 'status' => (int) $m[6], 'duration' => ($m[9] ?? '') === '' ? null : (float) $m[9], 'request' => ['client_ip' => $m[2], 'method' => $m[4], 'host' => $m[1] !== '' ? $m[1] : (string) ($this->stats->config['host'] ?? ''), 'uri' => $m[5],
            'headers' => array_map(fn ($v) => [$v], $headers)]];
    }

    /**
     * @param callable(int):void $keep keeps the position after the last line taken of the current log
     * @return array<string,int> what was taken
     */
    private function read(string $file, int $from, bool $current, int $maxBytes, callable $keep): array
    {
        $h = @fopen($file, 'rb');
        if ($h === false) {
            return [];
        }
        fseek($h, $from);
        $data = (string) fread($h, $maxBytes);
        fclose($h);
        $limit = $this->now - self::LAG;
        $lines = [];
        $loaded = [];
        $assets = (array) ($this->stats->config['assets'] ?? ['/assets/']);
        $pos = 0;
        $end = 0;
        // every whole line is read, the young ones too, for the styles that pages taken now loaded; only the old are taken
        $young = false;
        while (($nl = strpos($data, "\n", $pos)) !== false) {
            $raw = substr($data, $pos, $nl - $pos);
            $pos = $nl + 1;
            $d = str_starts_with($raw, '{') ? json_decode($raw, true) : $this->common($raw);
            $r = is_array($d) ? ($d['request'] ?? null) : null;
            if (is_array($r) && self::header($r, 'User-Agent') === null && is_string($d['user_agent'] ?? null)) {
                // a log that keeps no headers of the request, only its agent beside it (Uberspace since 10 December 2026)
                $r['headers'] = (array) ($r['headers'] ?? []) + ['User-Agent' => [$d['user_agent']]];
            }
            $at = is_array($r) ? strtotime((string) ($d['ts'] ?? '')) : false;
            if ($at === false || !is_array($r)) {
                if (!$young) {
                    $end = $pos;
                }
                continue;
            }
            $uri = (string) ($r['uri'] ?? '');
            foreach ($assets as $prefix) {
                if (str_starts_with($uri, (string) $prefix)) {
                    $loaded[self::key($r)][] = $at;
                }
            }
            if ($young || $at > $limit) {
                $young = true;
                continue;
            }
            $lines[] = [$d, $r, $at];
            $end = $pos;
        }
        $counts = ['lines' => 0, 'visits' => 0, 'requests' => 0, 'days' => 0];
        $days = [];
        $this->db->tx(function () use ($lines, $loaded, &$counts, &$days, $current, $keep, $from, $end): void {
            if ($current) {
                $keep($from + $end);
            }
            foreach ($lines as [$d, $r, $at]) {
                $counts['lines']++;
                $done = $this->take($d, $r, (int) $at, $loaded);
                if ($done !== null) {
                    $counts['requests']++;
                    $counts['visits'] += $done[1] ? 1 : 0;
                    $days[$done[0]] = true;
                }
            }
            $this->flush();
        });
        $counts['days'] = count($days);
        return $counts;
    }

    private static function key(array $r): string
    {
        return ($r['client_ip'] ?? '') . "\n" . (self::header($r, 'User-Agent') ?? '');
    }

    private static function header(array $r, string $name): ?string
    {
        foreach ((array) ($r['headers'] ?? []) as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
            }
        }
        return null;
    }

    /** @return array{0:string,1:bool}|null the day of the visit the request went to and whether it began it, or null when it does not count */
    private function take(array $d, array $r, int $at, array $loaded): ?array
    {
        $host = strtolower((string) ($r['host'] ?? ''));
        $site = $this->hosts[$host] ??= $this->sites->byHost($host);
        if ($site === null || ($site->domains[$host] ?? '') === 'alias' || in_array((string) ($r['client_ip'] ?? ''), (array) ($this->stats->config['own'] ?? []), true)) {
            return null;
        }
        $agent = self::header($r, 'User-Agent') ?? '';
        $this->answered($site, $d, $r, $at, $agent);
        if ((int) ($d['status'] ?? 0) === 404) {
            $this->missing($site, $r, $at, $agent);
            return null;
        }
        if (Classify::robot($agent) || Direct::declared($site)) {
            return null;   // a site whose pages tell their visits themselves: of its log only how it answered
        }
        $uri = (string) ($r['uri'] ?? '');
        $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?? ''));
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');
        $method = (string) ($r['method'] ?? '');
        $status = (int) ($d['status'] ?? 0);
        if ($path === '/_ramonak/click') {
            return $method === 'POST' && $status === 204 ? $this->click($site, $r, $at, $agent, $query) : null;
        }
        if (preg_match('~^/_ramonak/form/([a-z0-9_-]{1,64})$~', $path, $m)) {
            if ($method !== 'POST' || $status !== 303) {
                return null;   // the ticket of a form, asked as its page opens; a form refused
            }
            return $this->form($site, $m[1], $r, $at, $agent);
        }
        if (!in_array($method, ['GET', 'HEAD'], true) || ($status !== 200 && $status !== 304) || !$this->page($path)) {
            return null;
        }
        $human = self::header($r, 'Accept-Language') !== null && trim((string) self::header($r, 'Accept-Language')) !== '';
        foreach ($human ? [] : $loaded[self::key($r)] ?? [] as $t) {
            if ($t >= $at && $t - $at <= 60) {
                $human = true;
                break;
            }
        }
        if (!$human) {
            return null;
        }
        $lang = $site->language($path);
        $kind = 'page';
        $detail = '';
        if (Index::declared($site) !== null && Index::languageAt($site, $path) !== null) {
            parse_str($query, $q);
            $kind = 'search';
            $detail = Classify::mask(is_string($q['q'] ?? null) ? $q['q'] : '');
        }
        return $this->hit($site, $r, $at, $agent, $kind, $path, $detail, null, $query, $lang);
    }

    /** Whether a path is of a page, not of a file, of the engine or of the site's look. */
    private function page(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/_ramonak/') || str_starts_with($path, '/media/') || preg_match(self::NOT_PAGES, $path)) {
            return false;
        }
        foreach ((array) ($this->stats->config['assets'] ?? ['/assets/']) as $prefix) {
            if (str_starts_with($path, (string) $prefix)) {
                return false;
            }
        }
        return true;
    }

    /** How the site answered, to people and robots alike: the time a page took, an error of any address, a page an AI service read. */
    private function answered(Site $site, array $d, array $r, int $at, string $agent): void
    {
        $path = rawurldecode((string) (parse_url((string) ($r['uri'] ?? ''), PHP_URL_PATH) ?? ''));
        $status = (int) ($d['status'] ?? 0);
        $shown = in_array($status, [200, 304], true) && ($r['method'] ?? '') === 'GET' && $this->page($path);
        if ($path === '' || (!$shown && $status < 500)) {
            return;
        }
        $path = mb_substr($path, 0, 191);
        $of = $site->id . "\n" . $this->stats->day($at) . "\n";
        if ($shown && ($robot = Classify::ai($agent)) !== null) {
            $this->robots[$of . $robot . "\n" . $path] = ($this->robots[$of . $robot . "\n" . $path] ?? 0) + 1;
        }
        $timed = $status === 200 && is_numeric($d['duration'] ?? null);
        if (!$timed && $status < 500) {
            return;
        }
        $h = $this->health[$of . $path] ?? ['timed' => 0, 'ms' => 0, 'max_ms' => 0, 'slow' => 0, 'errors' => 0, 'error_at' => 0, 'error_status' => 0];
        if ($timed) {
            $ms = (int) round(1000 * (float) $d['duration']);
            $h = ['timed' => $h['timed'] + 1, 'ms' => $h['ms'] + $ms, 'max_ms' => max($h['max_ms'], $ms), 'slow' => $h['slow'] + ($ms >= Stats::SLOW ? 1 : 0)] + $h;
        } else {
            $h = ['errors' => $h['errors'] + 1, 'error_at' => $at, 'error_status' => $status] + $h;
        }
        $this->health[$of . $path] = $h;
    }

    /** What answered() added up in one read, added to what is kept. */
    private function flush(): void
    {
        foreach ($this->health as $k => $h) {
            [$site, $day, $path] = explode("\n", $k, 3);
            $added = $this->db->exec('UPDATE stat_health SET timed = timed + ?, ms = ms + ?, max_ms = CASE WHEN max_ms < ? THEN ? ELSE max_ms END, slow = slow + ?, errors = errors + ?,
                error_status = CASE WHEN error_at <= ? THEN ? ELSE error_status END, error_at = CASE WHEN error_at < ? THEN ? ELSE error_at END WHERE site_id = ? AND day = ? AND path = ?',
                [$h['timed'], $h['ms'], $h['max_ms'], $h['max_ms'], $h['slow'], $h['errors'], $h['error_at'], $h['error_status'], $h['error_at'], $h['error_at'], (int) $site, $day, $path]);
            if ($added === 0) {
                $this->db->exec('INSERT INTO stat_health (site_id, day, path, timed, ms, max_ms, slow, errors, error_at, error_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [(int) $site, $day, $path, $h['timed'], $h['ms'], $h['max_ms'], $h['slow'], $h['errors'], $h['error_at'], $h['error_status']]);
            }
        }
        foreach ($this->robots as $k => $times) {
            [$site, $day, $robot, $path] = explode("\n", $k, 4);
            if ($this->db->exec('UPDATE stat_robot SET times = times + ? WHERE site_id = ? AND day = ? AND robot = ? AND path = ?', [$times, (int) $site, $day, $robot, $path]) === 0) {
                $this->db->exec('INSERT INTO stat_robot (site_id, day, robot, path, times) VALUES (?, ?, ?, ?, ?)', [(int) $site, $day, $robot, $path, $times]);
            }
        }
        $this->health = $this->robots = [];
    }

    /**
     * A click the page told of (clicks.js), kept with the visit it was made in: also hours after its last page, as a page
     * may be read long before its phone number is touched. Without a visit it is not a person's the statistics know.
     * @return array{0:string,1:bool}|null
     */
    private function click(Site $site, array $r, int $at, string $agent, string $query): ?array
    {
        parse_str($query, $q);
        $name = is_string($q['n'] ?? null) ? $q['n'] : '';
        $path = is_string($q['p'] ?? null) ? $q['p'] : '';
        if (!preg_match(Stats::CLICK, $name) || !str_starts_with($path, '/')) {
            return null;
        }
        $visit = $this->db->one('SELECT id, day, ended_at FROM stat_visit WHERE site_id = ? AND client = ? AND ended_at >= ? AND started_at <= ? ORDER BY ended_at DESC LIMIT 1',
            [$site->id, $this->client($site, $r, $agent), $at - 12 * 3600, $at + 5]);
        if ($visit === null) {
            return null;
        }
        $this->db->insert('INSERT INTO stat_click (visit_id, at, name, path) VALUES (?, ?, ?, ?)', [$visit['id'], $at, $name, mb_substr(rawurldecode($path), 0, 191)]);
        if ($at > (int) $visit['ended_at'] && $at - (int) $visit['ended_at'] <= Stats::SESSION) {
            $this->db->exec('UPDATE stat_visit SET ended_at = ? WHERE id = ?', [$at, $visit['id']]);
        }
        $this->stats->touch($site->id, (string) $visit['day']);
        return [(string) $visit['day'], false];
    }

    private function client(Site $site, array $r, string $agent): string
    {
        return hash_hmac('sha256', $site->id . "\n" . (string) ($r['client_ip'] ?? '') . "\n" . $agent, $this->stats->salt);
    }

    /**
     * An address that answered 404 to a search robot, or to someone who came by a link: a page, a feed or a sitemap, not a
     * file of the site's look nor what scanners try (.env, .php, wp-*), which no one links to.
     */
    private function missing(Site $site, array $r, int $at, string $agent): void
    {
        $path = rawurldecode((string) (parse_url((string) ($r['uri'] ?? ''), PHP_URL_PATH) ?? ''));
        if (!in_array((string) ($r['method'] ?? ''), ['GET', 'HEAD'], true) || $path === '' || str_starts_with($path, '/_ramonak/')
            || preg_match(self::NOT_MISSING, $path)) {
            return;
        }
        foreach ((array) ($this->stats->config['assets'] ?? ['/assets/']) as $prefix) {
            if (str_starts_with($path, (string) $prefix)) {
                return;
            }
        }
        $referrer = self::header($r, 'Referer') ?? '';
        $robot = preg_match(Classify::SEARCH_ROBOT, $agent) === 1;
        if (!$robot && ($referrer === '' || Classify::robot($agent))) {
            return;
        }
        $path = mb_substr($path, 0, 191);
        $set = $robot ? 'robots = robots + 1' : 'linked = linked + 1, referrer = ?';
        $params = $robot ? [$at, $site->id, $path] : [mb_substr($referrer, 0, 191), $at, $site->id, $path];
        if ($this->db->exec("UPDATE stat_missing SET {$set}, last_at = ? WHERE site_id = ? AND path = ?", $params) === 0) {
            $this->db->exec('INSERT INTO stat_missing (site_id, path, robots, linked, first_at, last_at, referrer) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$site->id, $path, $robot ? 1 : 0, $robot ? 0 : 1, $at, $at, $robot ? '' : mb_substr($referrer, 0, 191)]);
        }
    }

    /** A form the site answered with 303: a lead when it kept what was sent, held while it doubts it, nothing when it kept nothing. */
    private function form(Site $site, string $name, array $r, int $at, string $agent): ?array
    {
        $entry = $this->db->one('SELECT e.id, e.page, e.lang, e.held FROM form_entry e WHERE e.site_id = ? AND e.form = ? AND e.created_at BETWEEN ? AND ?
            AND NOT EXISTS (SELECT 1 FROM stat_hit h WHERE h.entry_id = e.id) ORDER BY ABS(e.created_at - ?) LIMIT 1', [$site->id, $name, $at - 5, $at + 5, $at]);
        if ($entry === null) {
            return null;   // the trap, a limit or a refusal: nothing was kept
        }
        return $this->hit($site, $r, $at, $agent, $entry['held'] === null ? 'lead' : 'held', (string) $entry['page'], $name, (int) $entry['id'], '', (string) $entry['lang']);
    }

    /** @return array{0:string,1:bool} */
    private function hit(Site $site, array $r, int $at, string $agent, string $kind, string $path, string $detail, ?int $entry, string $query, string $lang): array
    {
        $ip = (string) ($r['client_ip'] ?? '');
        $client = $this->client($site, $r, $agent);
        $visit = $this->db->one('SELECT id, day FROM stat_visit WHERE site_id = ? AND client = ? AND ended_at >= ? AND started_at <= ? ORDER BY ended_at DESC LIMIT 1',
            [$site->id, $client, $at - Stats::SESSION, $at + 5]);
        $page = $kind === 'page' || $kind === 'search';
        $began = $visit === null;
        // Classify each counted page independently, even during an existing visit.
        $own = array_keys($site->domains);
        $source = Classify::source($query, self::header($r, 'Referer') ?? '', [...$own, ...array_map(fn ($d) => 'vynik.' . $d, $own)]);
        $acquisition = [
            'referrer' => self::header($r, 'Referer'),
            'uri' => (string) ($r['uri'] ?? ''),
            'user_agent' => $agent,
            'accept_language' => self::header($r, 'Accept-Language'),
            'search_phrase' => Classify::searchPhrase(self::header($r, 'Referer') ?? '', $source),
        ];
        parse_str($query, $parameters);
        $ysclid = $parameters['ysclid'] ?? null;
        $acquisitionJson = json_encode($acquisition, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $arrival = $page && ($source['source'] !== 'direct' || (is_string($ysclid) && $ysclid !== ''))
            ? json_encode($acquisition + ['source' => $source['source'], 'source_name' => $source['source_name'],
                'ysclid' => is_string($ysclid) && $ysclid !== '' ? $ysclid : null], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            : null;
        if ($visit === null) {
            $day = $this->stats->day($at);
            $agentOf = Classify::agent($agent);
            $id = $this->db->insert('INSERT INTO stat_visit (site_id, client, started_at, ended_at, day, lang, pages, leads, entry_page, last_page, source, source_name, referrer, campaign, country, device, os, browser, medium, term, content, acquisition)
                VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$site->id, $client, $at, $at, $day, $lang, $page ? $path : '', $page ? $path : '', $source['source'], mb_substr($source['source_name'], 0, 100),
                    mb_substr($source['referrer'], 0, 191), mb_substr($source['campaign'], 0, 191), $this->geo?->country($ip) ?? '', $agentOf['device'], $agentOf['os'], $agentOf['browser'],
                    mb_substr($source['medium'] ?? '', 0, 100), mb_substr($source['term'] ?? '', 0, 191), mb_substr($source['content'] ?? '', 0, 191), $acquisitionJson]);
            $visit = ['id' => $id, 'day' => $day];
        }
        $vain = $kind === 'search' && $detail !== '' && $this->stats->foundNothing($site, $detail, $at) ? 1 : 0;
        $this->db->insert('INSERT INTO stat_hit (visit_id, at, kind, path, detail, entry_id, acquisition, vain) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$visit['id'], $at, $kind, mb_substr($path, 0, 191), mb_substr($detail, 0, 191), $entry, $arrival, $vain]);
        if ($page) {
            $this->db->exec("UPDATE stat_visit SET pages = pages + 1, ended_at = ?, last_page = ?, entry_page = CASE WHEN entry_page = '' THEN ? ELSE entry_page END,
                lang = CASE WHEN lang = '' THEN ? ELSE lang END WHERE id = ?", [$at, mb_substr($path, 0, 191), mb_substr($path, 0, 191), $lang, $visit['id']]);
        } else {
            $this->db->exec('UPDATE stat_visit SET leads = leads + ?, ended_at = CASE WHEN ended_at < ? THEN ? ELSE ended_at END WHERE id = ?',
                [$kind === 'lead' ? 1 : 0, $at, $at, $visit['id']]);
        }
        $this->stats->touch($site->id, (string) $visit['day']);
        return [(string) $visit['day'], $began];
    }
}
