<?php
declare(strict_types=1);

namespace Ramonak\Vynik;

use Ramonak\Db;
use Ramonak\Http\Request;
use Ramonak\Http\Response;
use Ramonak\OperationError;
use Ramonak\Site;
use Ramonak\Sites;
use Ramonak\Stats\Stats;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * vynik.<domain of a site>: the statistics of that site as pages for people, drawn on the server with no script. A person
 * enters with a pass from the owner's Klucnik (Pass), which knows who may see which site; the browser then keeps a session
 * with no end of its own (Sessions). Klucnik's address: config vynik.klucnik, or vynik.sites.<site key> for one site.
 */
final class Vynik
{
    public const COOKIE = '__Host-vynik';
    public const STATE = '__Host-vynik-state';
    /** the longest a browser keeps a cookie; given again on every page, so a session used now and then never lapses */
    public const LIFETIME = 400 * 86400;
    /** address => dimension of the report */
    public const REPORTS = ['pages' => 'page', 'entry' => 'entry', 'exit' => 'exit', 'sources' => 'source_name', 'kinds' => 'source',
        'referrers' => 'referrer', 'campaigns' => 'campaign', 'search' => 'search', 'search-empty' => 'search_empty', 'leads' => 'lead', 'countries' => 'country',
        'devices' => 'device', 'systems' => 'os', 'browsers' => 'browser', 'languages' => 'lang', 'mediums' => 'medium', 'ad-terms' => 'term', 'ads' => 'content'];
    private const POLICY = "default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    private Sessions $sessions;
    private ?Environment $twig = null;

    /**
     * @param array<string,string> $bridge site key => bridge key
     * @param array<string,mixed> $config the configuration's vynik
     */
    public function __construct(private Db $db, private Stats $stats, private array $bridge, private array $config, private string $templates)
    {
        $this->sessions = new Sessions($db);
    }

    /** The site whose statistics a host shows: vynik. before one of its own domains (not an alias). */
    public static function siteOf(Sites $sites, string $host): ?Site
    {
        if (!str_starts_with($host, 'vynik.')) {
            return null;
        }
        $domain = substr($host, 6);
        $site = $sites->byHost($domain);
        return $site !== null && ($site->domains[$domain] ?? '') !== 'alias' ? $site : null;
    }

    /** The address of the Klucnik that lets people into the site's statistics, or null when none is configured. */
    public function klucnik(Site $site): ?string
    {
        $url = $this->config['sites'][$site->key] ?? $this->config['klucnik'] ?? null;
        return is_string($url) && preg_match('#^https://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#D', $url) ? rtrim($url, '/') : null;
    }

    public function sessions(): Sessions
    {
        return $this->sessions;
    }

    public function handle(Request $request, Site $site): Response
    {
        $words = Words::forBrowser($request->header('accept-language'));
        if ($request->path === '/_vynik/vynik.css') {
            return new Response(200, (string) file_get_contents($this->templates . '/vynik.css'),
                ['Content-Type' => 'text/css; charset=utf-8', 'Cache-Control' => 'public, max-age=86400']);
        }
        if ($request->path === '/_vynik/enter') {
            return $this->enter($request, $site, $words);
        }
        if ($request->path === '/robots.txt') {
            return $this->headers(Response::text("User-agent: *\nDisallow: /\n"));
        }
        $token = self::cookie($request, self::COOKIE);
        $session = $token === null ? null : $this->sessions->find($site, $token);
        if ($request->path === '/_vynik/leave' && $request->method === 'POST') {
            if ($token !== null) {
                $this->sessions->leave($site, $token);
            }
            return $this->headers(new Response(303, '', ['Location' => '/', 'Set-Cookie' => self::setCookie(self::COOKIE, '', 0)]));
        }
        if ($session === null) {
            return $this->login($request, $site, $words);
        }
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return $this->headers(new Response(405, '', ['Allow' => 'GET, HEAD']));
        }
        parse_str($request->query, $q);
        try {
            $period = $this->period($q);
            $slug = trim($request->path, '/');
            $response = match (true) {
                $slug === '' => $this->overview($site, $words, $period),
                $slug === 'visits' => $this->journal($site, $words, $period, (int) ($q['before'] ?? 0)),
                $slug === 'phrases' => $this->phrasesPage($site, $words, $period, is_string($q['by'] ?? null) ? $q['by'] : ''),
                $slug === 'clicks' => $this->clicksPage($site, $words, $period),
                $slug === 'ai-robots' => $this->robotsPage($site, $words, $period),
                $slug === 'health' => $this->healthPage($site, $words, $period),
                isset(self::REPORTS[$slug]) => $this->report($site, $words, $period, $slug),
                default => null,
            };
        } catch (OperationError) {
            $response = null;
        }
        if ($response === null) {
            return $this->page('message.twig', $this->context($site, $words, $this->period([]), '') + ['message' => '404'], 404);
        }
        // the session's cookie given again: it lives as long as the session, which ends only by revocation
        $response->headers['Set-Cookie'] = self::setCookie(self::COOKIE, (string) $token, self::LIFETIME);
        return $response;
    }

    private function enter(Request $request, Site $site, Words $words): Response
    {
        parse_str($request->query, $q);
        $pass = is_string($q['pass'] ?? null) ? $q['pass'] : '';
        $claims = Pass::read((string) ($this->bridge[$site->key] ?? ''), $pass, $this->db->now());
        $state = (string) ($claims['state'] ?? '');
        $ok = $claims !== null && $claims['site'] === $site->key && $claims['host'] === $request->host
            && ($state === '' || hash_equals((string) self::cookie($request, self::STATE), $state));
        if ($ok) {
            // a pass is taken once
            $this->db->exec('DELETE FROM bridge_nonce WHERE seen_at < ?', [$this->db->now() - 600]);
            try {
                $this->db->exec('INSERT INTO bridge_nonce (nonce, seen_at) VALUES (?, ?)', [hash('sha256', $pass), $this->db->now()]);
            } catch (\PDOException) {
                $ok = false;
            }
        }
        if (!$ok) {
            return $this->login($request, $site, $words, 'pass_refused', 403);
        }
        $token = $this->sessions->open($site, (string) $claims['member'], is_string($claims['name'] ?? null) ? $claims['name'] : '');
        return $this->headers(new Response(303, '', ['Location' => '/', 'Set-Cookie' => self::setCookie(self::COOKIE, $token, self::LIFETIME)]));
    }

    private function login(Request $request, Site $site, Words $words, string $error = '', int $status = 200): Response
    {
        $klucnik = $this->klucnik($site);
        // the state the browser already has is kept: a second answer (another tab, a page asked again) must not change the
        // state the browser is signing in with
        $had = (string) self::cookie($request, self::STATE);
        $state = preg_match('/^[0-9a-f]{32}$/D', $had) ? $had : bin2hex(random_bytes(16));
        $context = ['words' => $words->all(), 'site' => ['name' => $site->name($words->lang === 'ru' ? 'ru' : 'en'), 'domain' => $site->primaryDomain()],
            'error' => $error === '' ? null : $words($error), 'enter' => $klucnik === null ? null
                : $klucnik . '/vynik/enter?' . http_build_query(['site' => $site->key, 'host' => $request->host, 'state' => $state])];
        $response = $this->page('login.twig', $context, $status);
        if ($klucnik !== null) {
            $response->headers['Set-Cookie'] = self::setCookie(self::STATE, $state, 600);
        }
        return $response;
    }

    /** @return array{from:string,to:string,days:?int,query:string} the period asked (days, or from and to), the last 30 days by default */
    private function period(array $q): array
    {
        $days = is_string($q['days'] ?? null) && in_array($q['days'], ['7', '30', '90', '365'], true) ? (int) $q['days'] : null;
        if ($days === null && is_string($q['from'] ?? null) && is_string($q['to'] ?? null) && $q['from'] !== '' && $q['to'] !== '') {
            [$from, $to] = $this->stats->period(['from' => $q['from'], 'to' => $q['to']]);
            return ['from' => $from, 'to' => $to, 'days' => null, 'query' => http_build_query(['from' => $from, 'to' => $to])];
        }
        $days ??= 30;
        [$from, $to] = $this->stats->period(['from' => (new \DateTimeImmutable($this->stats->day($this->db->now())))->modify('-' . ($days - 1) . ' days')->format('Y-m-d')]);
        return ['from' => $from, 'to' => $to, 'days' => $days, 'query' => $days === 30 ? '' : http_build_query(['days' => $days])];
    }

    /** What every page knows: the words, the site, the menu and the period. */
    private function context(Site $site, Words $words, array $period, string $here): array
    {
        $menu = [['href' => '/', 'title' => $words('overview'), 'here' => $here === '']];
        $menu[] = ['href' => '/visits', 'title' => $words('journal'), 'here' => $here === 'visits'];
        $menu[] = ['href' => '/phrases', 'title' => $words('phrases'), 'here' => $here === 'phrases'];
        foreach (['clicks' => 'clicked', 'ai-robots' => 'robots', 'health' => 'health'] as $slug => $word) {
            $menu[] = ['href' => '/' . $slug, 'title' => $words($word), 'here' => $here === $slug];
        }
        foreach (self::REPORTS as $slug => $dimension) {
            $menu[] = ['href' => '/' . $slug, 'title' => $words('d_' . $dimension), 'here' => $here === $slug];
        }
        $q = $period['query'] === '' ? '' : '?' . $period['query'];
        foreach ($menu as &$m) {
            $m['href'] .= $q;
        }
        $periods = [];
        foreach ([7, 30, 90, 365] as $d) {
            $periods[] = ['href' => '/' . $here . ($d === 30 ? '' : '?days=' . $d), 'title' => $words('days_' . $d), 'here' => $period['days'] === $d];
        }
        return ['words' => $words->all(), 'site' => ['name' => $site->name($words->lang === 'ru' ? 'ru' : 'en'), 'domain' => $site->primaryDomain()],
            'menu' => $menu, 'periods' => $periods, 'period' => $period + ['here' => '/' . $here, 'shown' => self::date($period['from']) . ' – ' . self::date($period['to'])]];
    }

    private function overview(Site $site, Words $words, array $period): Response
    {
        $summary = $this->stats->summary($site, ['from' => $period['from'], 'to' => $period['to']]);
        $t = $summary['total'];
        $totals = [['title' => $words('visits'), 'value' => self::n($t['visits'])], ['title' => $words('pages'), 'value' => self::n($t['pages'])],
            ['title' => $words('leads'), 'value' => self::n($t['leads'])], ['title' => $words('lead_rate'), 'value' => self::percent($t['lead_rate'])],
            ['title' => $words('bounce_rate'), 'value' => self::percent($t['bounce_rate'])],
            ['title' => $words('average'), 'value' => self::duration($t['average_seconds'])]];
        $days = array_map(fn ($d) => ['label' => self::date($d['day'], false), 'value' => $d['visits'], 'mark' => $d['leads'],
            'title' => self::date($d['day']) . ': ' . $words('visits') . ' ' . $d['visits'] . ', ' . $words('pages') . ' ' . $d['pages'] . ', ' . $words('leads') . ' ' . $d['leads']], $summary['days']);
        $byHour = array_column($summary['last_24_hours'], 'visits', 'hour');
        $hours = [];
        $now = (new \DateTimeImmutable('@' . $this->db->now()))->setTimezone($this->stats->zone());
        for ($i = 23; $i >= 0; $i--) {
            $h = $now->modify('-' . $i . ' hours');
            $n = (int) ($byHour[$h->format('Y-m-d H:00')] ?? 0);
            $hours[] = ['label' => $h->format('H'), 'value' => $n, 'title' => $h->format('d.m H:00') . ': ' . $words('visits') . ' ' . $n];
        }
        $tops = [];
        foreach (['sources' => 'source_name', 'pages' => 'page', 'countries' => 'country', 'devices' => 'device', 'leads' => 'lead', 'search' => 'search'] as $slug => $dimension) {
            $tops[] = ['href' => '/' . $slug . ($period['query'] === '' ? '' : '?' . $period['query']), 'title' => $words('d_' . $dimension),
                'rows' => $this->rows($site, $words, $dimension, $period, 6, $t['visits'])];
        }
        return $this->page('overview.twig', $this->context($site, $words, $period, '') + ['totals' => $totals,
            'chart_days' => Chart::bars($days, $words('by_day')), 'chart_hours' => Chart::bars($hours, $words('last_24')), 'tops' => $tops,
            'phrases' => $this->phraseRows($site, $period, 'phrase', 8)]);
    }

    private function report(Site $site, Words $words, array $period, string $slug): Response
    {
        $dimension = self::REPORTS[$slug];
        $total = $this->stats->summary($site, ['from' => $period['from'], 'to' => $period['to']])['total']['visits'];
        return $this->page('report.twig', $this->context($site, $words, $period, $slug) + ['title' => $words('d_' . $dimension),
            'rows' => $this->rows($site, $words, $dimension, $period, 500, $total), 'dimension' => $dimension]);
    }

    /** @return list<array<string,mixed>> the rows of a report as a reader sees them */
    private function rows(Site $site, Words $words, string $dimension, array $period, int $limit, int $total): array
    {
        $rows = $this->stats->breakdown($site, ['dimension' => $dimension, 'from' => $period['from'], 'to' => $period['to'], 'limit' => $limit])['rows'];
        return array_map(fn ($r) => ['value' => $words->value($dimension, $r['value']),
            'link' => in_array($dimension, ['page', 'entry', 'exit', 'lead'], true) && str_starts_with($r['value'], '/') ? $site->url($r['value']) : null,
            'visits' => self::n($r['visits']), 'pages' => self::n($r['pages']), 'leads' => self::n($r['leads']),
            'lead_rate' => self::percent($r['lead_rate']), 'bounce_rate' => self::percent($r['bounce_rate']), 'average' => self::duration($r['average_seconds']),
            'share' => $total > 0 ? round(min(1, $r['visits'] / $total), 3) : 0], $rows);
    }

    private function journal(Site $site, Words $words, array $period, int $before): Response
    {
        $found = $this->stats->visits($site, ['from' => $period['from'], 'to' => $period['to'], 'limit' => 50] + ($before > 0 ? ['before' => $before] : []));
        $zone = $this->stats->zone();
        $time = fn (int $at, string $f) => (new \DateTimeImmutable('@' . $at))->setTimezone($zone)->format($f);
        $visits = array_map(fn ($v) => [
            'when' => $time($v['started_at'], 'd.m.Y H:i'), 'country' => $v['country'] === '' ? '' : $words->value('country', $v['country']),
            'device' => implode(' · ', array_filter([$v['device'] === '' ? '' : $words->value('device', $v['device']), $v['os'], $v['browser']])),
            'source' => $words->value('source_name', $v['source'] . ($v['source_name'] !== '' ? '|' . $v['source_name'] : '')),
            'referrer' => $v['referrer'], 'campaign' => implode(' · ', array_filter([$v['campaign'], $v['term']])), 'lang' => $v['lang'], 'pages' => $v['pages'], 'leads' => $v['leads'],
            'duration' => self::duration($v['ended_at'] - $v['started_at']),
            'requests' => array_map(fn ($h) => ['at' => $time($h['at'], 'H:i:s'), 'path' => $h['path'], 'link' => $site->url($h['path']),
                'note' => match ($h['kind']) { 'lead' => $words('lead'), 'click' => $words('click_kind') . ': ' . $words->value('click', $h['detail'] ?? ''),
                    'search' => $words('search_kind') . ': ' . ($h['detail'] ?? '') . (isset($h['found']) ? ' (' . $words('nothing_found') . ')' : ''), default => '' }], $v['requests']),
        ], $found['visits']);
        $more = $found['more'] === null ? null : '/visits?' . http_build_query(['before' => $found['more']['before']] + ($period['query'] === '' ? [] : self::query($period['query'])));
        return $this->page('visits.twig', $this->context($site, $words, $period, 'visits') + ['visits' => $visits, 'more' => $more]);
    }

    /** @return array{rows:list<array<string,mixed>>,latest:array<string,string>} phrases (or pages) as a reader sees them */
    private function phraseRows(Site $site, array $period, string $by, int $limit): array
    {
        $found = $this->stats->phrases($site, ['from' => $period['from'], 'to' => $period['to'], 'by' => $by, 'limit' => $limit]);
        return ['latest' => array_map(fn ($d) => self::date((string) $d), $found['latest']), 'rows' => array_map(fn ($r) => ['value' => $r['value'],
            'link' => $by === 'page' ? $site->url($r['value']) : null, 'engines' => implode(', ', array_map('ucfirst', $r['engines'])),
            'impressions' => self::n($r['impressions']), 'clicks' => self::n($r['clicks']), 'ctr' => self::percent((float) $r['ctr']),
            'position' => number_format((float) $r['position'], 1, ',', ''), 'top' => $r['top'],
            'top_link' => $by === 'phrase' && $r['top'] !== '' ? $site->url($r['top']) : null], $found['rows'])];
    }

    private function phrasesPage(Site $site, Words $words, array $period, string $by): Response
    {
        $by = $by === 'page' ? 'page' : 'phrase';
        $q = $period['query'] === '' ? '' : '&' . $period['query'];
        return $this->page('phrases.twig', $this->context($site, $words, $period, 'phrases') + ['by' => $by, 'phrases' => $this->phraseRows($site, $period, $by, 500),
            'tabs' => [['href' => '/phrases?by=phrase' . $q, 'title' => $words('by_phrase'), 'here' => $by === 'phrase'],
                ['href' => '/phrases?by=page' . $q, 'title' => $words('by_page'), 'here' => $by === 'page']]]);
    }

    private function clicksPage(Site $site, Words $words, array $period): Response
    {
        $rows = fn (string $dimension) => $this->stats->breakdown($site, ['dimension' => $dimension, 'from' => $period['from'], 'to' => $period['to'], 'limit' => 500])['rows'];
        $figures = fn (array $r) => [self::n($r['clicks']), self::n($r['visits']), self::percent($r['lead_rate'])];
        $heads = [$words('times'), $words('visits'), $words('lead_rate')];
        return $this->tables($site, $words, $period, 'clicks', 'clicked', [
            ['title' => $words('clicked_what'), 'heads' => [$words('value'), ...$heads], 'empty' => $words('nothing'),
                'rows' => array_map(fn ($r) => ['value' => $words->value('click', $r['value']), 'cells' => $figures($r)], $rows('click'))],
            ['title' => $words('clicked_where'), 'heads' => [$words('page'), ...$heads], 'empty' => $words('nothing'),
                'rows' => array_map(function ($r) use ($site, $words, $figures) {
                    [$name, $path] = array_pad(explode('|', $r['value'], 2), 2, '');
                    return ['value' => $path, 'link' => $site->url($path), 'note' => $words->value('click', $name), 'cells' => $figures($r)];
                }, $rows('click_page'))],
        ]);
    }

    private function robotsPage(Site $site, Words $words, array $period): Response
    {
        $found = $this->stats->robots($site, ['from' => $period['from'], 'to' => $period['to'], 'limit' => 500]);
        return $this->tables($site, $words, $period, 'ai-robots', 'robots', [
            ['title' => $words('robots_which'), 'heads' => [$words('robot'), $words('reads'), $words('pages_n'), $words('last_day')], 'empty' => $words('nothing'),
                'rows' => array_map(fn ($r) => ['value' => $r['robot'], 'note' => $r['purpose'] === '' ? '' : $words('p_' . $r['purpose']),
                    'cells' => [self::n($r['requests']), self::n($r['pages']), self::date($r['last_day'])]], $found['robots'])],
            ['title' => $words('robots_pages'), 'heads' => [$words('page'), $words('reads')], 'empty' => $words('nothing'),
                'rows' => array_map(fn ($r) => ['value' => $r['path'], 'link' => $site->url($r['path']), 'note' => implode(', ', $r['robots']), 'cells' => [self::n($r['requests'])]], $found['pages'])],
        ]);
    }

    private function healthPage(Site $site, Words $words, array $period): Response
    {
        $found = $this->stats->health($site, ['from' => $period['from'], 'to' => $period['to'], 'limit' => 100]);
        $zone = $this->stats->zone();
        return $this->tables($site, $words, $period, 'health', 'health', [
            ['title' => $words('errors'), 'heads' => [$words('page'), $words('times'), $words('error_code'), $words('last_day')], 'empty' => $words('no_errors'),
                'rows' => array_map(fn ($r) => ['value' => $r['path'], 'link' => $site->url($r['path']), 'cells' => [self::n($r['errors']), (string) $r['last_status'],
                    (new \DateTimeImmutable('@' . $r['last_at']))->setTimezone($zone)->format('d.m.Y H:i')]], $found['errors'])],
            ['title' => $words('slowest'), 'heads' => [$words('page'), $words('average_time'), $words('longest'), $words('slow_n'), $words('answers')], 'empty' => $words('no_times'),
                'rows' => array_map(fn ($r) => ['value' => $r['path'], 'link' => $site->url($r['path']),
                    'cells' => [$words->time($r['average_ms']), $words->time($r['max_ms']), self::n($r['slow']), self::n($r['requests'])]], $found['slowest'])],
        ]);
    }

    /** A page of tables: each {title, heads, rows: [{value, link?, note?, cells}], empty: what it says without rows}. */
    private function tables(Site $site, Words $words, array $period, string $slug, string $word, array $tables): Response
    {
        return $this->page('tables.twig', $this->context($site, $words, $period, $slug) + ['title' => $words($word), 'note' => $words($word . '_note'), 'tables' => $tables]);
    }

    private function page(string $template, array $context, int $status = 200): Response
    {
        $this->twig ??= new Environment(new FilesystemLoader($this->templates), ['autoescape' => 'html', 'strict_variables' => true]);
        return $this->headers(Response::html($this->twig->render($template, $context), $status));
    }

    /** The headers of every answer of vynik: its own policy, never kept, never indexed, nothing told to the sites it links to. */
    private function headers(Response $response): Response
    {
        $response->headers += ['Content-Security-Policy' => self::POLICY, 'X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer'];
        return $response;
    }

    private static function cookie(Request $request, string $name): ?string
    {
        foreach (explode(';', (string) $request->header('cookie')) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($k === $name && $v !== '') {
                return $v;
            }
        }
        return null;
    }

    private static function setCookie(string $name, string $value, int $maxAge): string
    {
        return $name . '=' . $value . '; Path=/; Max-Age=' . $maxAge . '; Secure; HttpOnly; SameSite=Lax';
    }

    private static function query(string $query): array
    {
        parse_str($query, $q);
        return $q;
    }

    private static function n(int $n): string
    {
        return number_format($n, 0, ',', "\u{202F}");
    }

    private static function percent(float $share): string
    {
        return round($share * 100) . "\u{202F}%";
    }

    private static function duration(int $seconds): string
    {
        return $seconds >= 3600 ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private static function date(string $day, bool $year = true): string
    {
        [$y, $m, $d] = explode('-', $day);
        return $d . '.' . $m . ($year ? '.' . $y : '');
    }
}
