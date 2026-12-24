<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Forms\Forms;
use Ramonak\Forms\Mailer;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\OperationError;
use Ramonak\Site;
use Ramonak\Stats\Classify;
use Ramonak\Stats\GeoIp;

/** The statistics of the example site from an access log of Caddy: what counts, visits, sources, forms, rotation, reports. */
final class StatsTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
    private const YANDEX = 'Mozilla/5.0 (Linux; Android 14; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 YaBrowser/24.12.0.0 Mobile Safari/537.36';
    private const BOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    private string $dir;
    private string $log;
    private Kernel $k;
    private Site $site;
    private Actor $reader;
    private int $t0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-stats-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/logs', 0777, true);
        $this->log = $this->dir . '/logs/access.log';
        touch($this->log);
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false, 'forms_salt' => 'test-salt',
            'stats' => ['log' => $this->log, 'timezone' => 'Europe/Warsaw', 'own' => ['10.0.0.0'], 'geoip' => (string) getenv('RAMONAK_TEST_MMDB')]]));
        $this->k->migrate();
        $this->site = $this->k->sites->sync('example');
        $this->k->mailer = new class extends Mailer {
            public function send(array $to, string $subject, string $body, ?string $replyTo = null): void {}
        };
        $this->reader = new Actor('m-1', 'staff', 'claude');
        // yesterday at ten: every request of a test on one day, whatever the hour it runs
        $this->t0 = (new \DateTimeImmutable('yesterday 10:00', new \DateTimeZone('Europe/Warsaw')))->getTimestamp();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function line(int $at, string $uri, string $ip, string $agent, array $headers = [], int $status = 200, string $method = 'GET', string $host = 'example.test', ?float $duration = null): string
    {
        $h = ['User-Agent' => [$agent]];
        foreach ($headers as $k => $v) {
            $h[$k] = [$v];
        }
        return json_encode(['level' => 'info', 'ts' => (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d\TH:i:s.vO'),
            'request' => ['client_ip' => $ip, 'proto' => 'HTTP/2.0', 'method' => $method, 'host' => $host, 'uri' => $uri, 'headers' => $h],
            'size' => 100, 'status' => $status] + ($duration === null ? [] : ['duration' => $duration]), JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function write(string ...$lines): void
    {
        file_put_contents($this->log, implode('', $lines), FILE_APPEND);
    }

    /** A form sent through the engine at $at, as a person (with a ticket) or held (without one); its entry's id. */
    private function send(int $at, bool $person): int
    {
        $data = ['_back' => '/en/contacts', 'name' => 'Anna', 'contact' => 'anna@example.org', 'message' => 'Hello', 'consent' => 'on', 'website' => '',
            '_ticket' => $person ? Forms::ticket('test-salt', 'example', 'contact', $this->k->db->now() - 20) : ''];
        $this->k->handle(new Request('POST', 'example.test', '/_ramonak/form/contact', '', ['origin' => 'https://example.test'], http_build_query($data), true, '198.51.0.0'));
        $id = (int) $this->k->db->value('SELECT MAX(id) FROM form_entry');
        $this->k->db->exec('UPDATE form_entry SET created_at = ? WHERE id = ?', [$at, $id]);
        return $id;
    }

    private function op(string $name, array $input = []): array
    {
        return $this->k->operations->run($this->site, $this->reader, $name, $input);
    }

    public function testVisitsAreMadeOfThePagesPeopleSee(): void
    {
        $t = $this->t0;
        $lang = ['Accept-Language' => 'en-US,en;q=0.9'];
        $lead = $this->send($t + 100, true);
        $held = $this->send($t + 110, false);
        $this->write(
            // a person from Yandex reads two pages and sends the form
            $this->line($t, '/en/contacts', '198.51.0.0', self::CHROME, $lang + ['Referer' => 'https://yandex.ru/']),
            $this->line($t + 1, '/assets/site.css', '198.51.0.0', self::CHROME, $lang),
            $this->line($t + 2, '/_ramonak/form/contact?ticket', '198.51.0.0', self::CHROME, $lang),
            $this->line($t + 2, '/manifest.webmanifest', '198.51.0.0', self::CHROME, $lang),
            $this->line($t + 40, '/en', '198.51.0.0', self::CHROME, $lang, 304),
            $this->line($t + 100, '/_ramonak/form/contact', '198.51.0.0', self::CHROME, $lang, 303, 'POST'),
            $this->line($t + 110, '/_ramonak/form/contact', '198.51.0.0', self::CHROME, $lang, 303, 'POST'),
            // a robot that names itself, one that says no language and loads nothing, the hosting itself, an alias, a page not found
            $this->line($t + 5, '/en', '66.249.0.0', self::BOT, $lang),
            $this->line($t + 6, '/en', '203.0.0.0', self::CHROME),
            $this->line($t + 7, '/en', '10.0.0.0', self::CHROME, $lang),
            $this->line($t + 8, '/en', '198.51.0.0', self::CHROME, $lang, 301, 'GET', 'www.example.test'),
            $this->line($t + 9, '/nowhere', '198.51.0.0', self::CHROME, $lang, 404),
            // a phone without Accept-Language that loads the site's styles within a minute: a person
            $this->line($t + 300, '/be?utm_source=newsletter&utm_campaign=winter&utm_medium=email', '192.0.0.0', self::IPHONE),
            $this->line($t + 320, '/assets/site.css', '192.0.0.0', self::IPHONE),
            // the first person comes back after more than half an hour: a visit of its own, from a search of the site
            $this->line($t + 2000, '/en/search?q=write+to+anna@example.org', '198.51.0.0', self::CHROME, $lang + ['Referer' => 'https://example.test/en']),
            // too young to be taken yet
            $this->line($this->k->db->now() - 10, '/en', '192.0.0.0', self::YANDEX, $lang),
        );
        $run = $this->k->collectStats();
        $this->assertSame(3, $run['visits']);
        $this->assertSame(6, $run['requests'], '2 pages, a lead, a held form, a campaign page, a search');

        $journal = $this->op('stats.visits', ['from' => '2000-01-01'])['visits'];
        $this->assertCount(3, $journal);
        [$back, $campaign, $first] = $journal;
        $this->assertSame(['search', 'Yandex', 'yandex.ru', 2, 1], [$first['source'], $first['source_name'], $first['referrer'], $first['pages'], $first['leads']]);
        $this->assertSame(['desktop', 'Windows', 'Chrome', 'en'], [$first['device'], $first['os'], $first['browser'], $first['lang']]);
        $this->assertSame(['page', 'page', 'lead'], array_column($first['requests'], 'kind'), 'the held form is not shown');
        $this->assertSame(['campaign', 'newsletter', 'winter', 'email', 'smartphone', 'iOS', 'Safari', 'be'],
            [$campaign['source'], $campaign['source_name'], $campaign['campaign'], $campaign['medium'], $campaign['device'], $campaign['os'], $campaign['browser'], $campaign['lang']]);
        $this->assertSame(['direct', 'search', 'write to [email]'], [$back['source'], $back['requests'][0]['kind'], $back['requests'][0]['detail']]);

        $day = $this->k->stats->day($t);
        $summary = $this->op('stats.summary', ['from' => $day, 'to' => $this->k->stats->day($t + 2000)]);
        $this->assertSame(['visits' => 3, 'pages' => 4, 'leads' => 1], array_intersect_key($summary['total'], ['visits' => 0, 'pages' => 0, 'leads' => 0]));
        $this->assertEqualsWithDelta(2 / 3, $summary['total']['bounce_rate'], 0.001);

        // a held form released: a lead of its visit, on its day
        $this->k->operations->run($this->site, new Actor('m-1', 'trusted', 'claude'), 'form.release', ['entries' => [$held]]);
        $this->assertSame(2, $this->op('stats.summary', ['from' => $day, 'to' => $day])['total']['leads']);
        $leads = $this->op('stats.breakdown', ['dimension' => 'lead', 'from' => $day, 'to' => $day])['rows'];
        $this->assertSame([['/en/contacts', 2]], array_map(fn ($r) => [$r['value'], $r['leads']], $leads));
        // an entry deleted for good: its lead stays counted
        $this->k->operations->run($this->site, new Actor('m-1', 'trusted', 'claude'), 'form.delete', ['entries' => [$lead]]);
        $this->assertSame(2, $this->op('stats.summary', ['from' => $day, 'to' => $day])['total']['leads']);

        $pages = $this->op('stats.breakdown', ['dimension' => 'page', 'from' => $day, 'to' => $day])['rows'];
        $this->assertEqualsCanonicalizing(['/be', '/en', '/en/contacts'], array_column($pages, 'value'));
        $sources = array_column($this->op('stats.breakdown', ['dimension' => 'source_name', 'from' => $day, 'to' => $day])['rows'], 'visits', 'value');
        $this->assertSame(['campaign|newsletter' => 1, 'search|Yandex' => 1], array_intersect_key($sources, ['campaign|newsletter' => 0, 'search|Yandex' => 0]));

        // the young line is taken by a later run, once old enough; nothing is taken twice
        $this->assertSame(0, $this->k->collectStats()['requests']);
    }

    public function testAddressesThatAnswerNothingToSearchRobotsOrLinksAreListedByTheAudit(): void
    {
        $t = $this->t0;
        $editor = new Actor('m-2', 'trusted', 'claude');
        $this->k->operations->run($this->site, $editor, 'redirect.set', ['path' => '/old/page', 'target' => '/en']);
        $this->write(
            // a feed the old site had, asked by a search robot twice; a page another site links to
            $this->line($t, '/newsfeed.rss', '66.249.0.0', self::BOT, [], 404),
            $this->line($t + 5, '/newsfeed.rss', '66.249.0.0', self::BOT, [], 404),
            $this->line($t + 9, '/en/lost-page', '198.51.0.0', self::CHROME, ['Referer' => 'https://other.example/links'], 404),
            // what scanners try, an address typed by hand, a form refused: no one is sent there
            $this->line($t + 12, '/.env', '203.0.113.0', self::CHROME, ['Referer' => 'https://x.example/'], 404),
            $this->line($t + 14, '/wp-login.php', '66.249.0.0', self::BOT, [], 404),
            $this->line($t + 16, '/typed-by-hand', '198.51.0.0', self::CHROME, [], 404),
            $this->line($t + 17, '/en/lost-page', '198.51.0.0', self::CHROME, ['Referer' => 'https://other.example/links'], 404, 'POST'),
            // an old address under a prefix, lost before the engine learned to follow it
            $this->line($t + 18, '/en/old/page', '66.249.0.0', self::BOT, [], 404),
        );
        $this->k->collectStats();
        $missing = $this->op('seo.audit')['issues']['missing_addresses'];
        $this->assertSame([['/newsfeed.rss', 2, 0], ['/en/lost-page', 0, 1]], array_map(fn ($m) => [$m['path'], $m['robots'], $m['linked']], $missing),
            'what a robot or a link still finds nothing at; an address the engine now follows is no longer missing');
        $this->assertSame('https://other.example/links', $missing[1]['referrer']);
        $this->k->operations->run($this->site, $editor, 'redirect.set', ['path' => '/newsfeed.rss', 'target' => '/en']);
        $this->assertSame(['/en/lost-page'], array_column($this->op('seo.audit')['issues']['missing_addresses'], 'path'), 'a redirect made ends the issue');
    }

    public function testALogWithoutHeadersStillTellsRobotsFromPeople(): void
    {
        $t = $this->t0;
        $plain = fn (int $at, string $uri, string $ip, string $agent, int $status = 200) => json_encode(['level' => 'info',
            'ts' => (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d\TH:i:s.vO'),
            'request' => ['client_ip' => $ip, 'proto' => 'HTTP/2.0', 'method' => 'GET', 'host' => 'example.test', 'uri' => $uri],
            'size' => 100, 'status' => $status, 'user_agent' => $agent], JSON_UNESCAPED_SLASHES) . "\n";
        $this->write(
            // a person: a page and the site's styles within a minute; a search robot finding nothing
            $plain($t, '/en', '198.51.0.0', self::CHROME),
            $plain($t + 1, '/assets/site.css', '198.51.0.0', self::CHROME),
            $plain($t + 5, '/en', '66.249.0.0', self::BOT),
            $plain($t + 6, '/en/gone-page', '66.249.0.0', self::BOT, 404),
        );
        $this->assertSame(1, $this->k->collectStats()['visits'], 'the agent beside the request tells the robot from the person');
        $this->assertSame(['/en/gone-page'], array_column($this->op('seo.audit')['issues']['missing_addresses'], 'path'));
    }

    public function testAcquisitionKeepsOriginalSignals(): void
    {
        $referrer = 'https://www.google.com/search?q=legal+help&unknown=one%2Btwo&unknown=three';
        $uri = '/en?new_parameter=a%20b&new_parameter=c';
        $this->write($this->line($this->t0, $uri, '198.51.0.0', self::CHROME,
            ['Accept-Language' => 'en-US,en;q=0.9', 'Referer' => $referrer]));
        $this->k->collectStats();
        $visit = $this->op('stats.visits')['visits'][0];
        $this->assertSame('google.com', $visit['referrer']);
        $this->assertSame(['referrer' => $referrer, 'uri' => $uri, 'user_agent' => self::CHROME,
            'accept_language' => 'en-US,en;q=0.9', 'search_phrase' => 'legal help'], $visit['acquisition']);
        $this->assertNull(Classify::searchPhrase('https://google.com/', ['source' => 'search', 'source_name' => 'Google']));
        $this->assertSame('legal help', Classify::searchPhrase('https://yandex.ru/search/?text=legal+help',
            ['source' => 'search', 'source_name' => 'Yandex']));
    }

    public function testExternalArrivalsAreKeptWithinOneVisit(): void
    {
        $t = $this->t0;
        $lang = ['Accept-Language' => 'en'];
        $this->write(
            $this->line($t, '/en', '198.51.0.0', self::CHROME, $lang + ['Referer' => 'https://www.google.com/']),
            $this->line($t + 20, '/be?ysclid=example123&other=a%2Bb', '198.51.0.0', self::CHROME, $lang + ['Referer' => 'https://ya.ru/']),
            $this->line($t + 40, '/en/contacts', '198.51.0.0', self::CHROME, $lang + ['Referer' => 'https://www.bing.com/search?q=legal+help']),
            $this->line($t + 60, '/en', '198.51.0.0', self::CHROME, $lang + ['Referer' => 'https://example.test/en/contacts'])
        );
        $this->k->collectStats();
        $visits = $this->op('stats.visits')['visits'];
        $this->assertCount(1, $visits);
        $this->assertSame('Google', $visits[0]['source_name']);
        $hits = $visits[0]['requests'];
        $this->assertCount(4, $hits);
        $this->assertSame(['Google', 'Yandex', 'Bing'], array_map(fn ($h) => $h['acquisition']['source_name'], array_slice($hits, 0, 3)));
        $this->assertSame('example123', $hits[1]['acquisition']['ysclid']);
        $this->assertSame('/be?ysclid=example123&other=a%2Bb', $hits[1]['acquisition']['uri']);
        $this->assertNull($hits[1]['acquisition']['search_phrase']);
        $this->assertSame('legal help', $hits[2]['acquisition']['search_phrase']);
        $this->assertArrayNotHasKey('acquisition', $hits[3]);
    }

    public function testARotatedLogIsFinishedBeforeTheNewOne(): void
    {
        $t = $this->t0;
        $lang = ['Accept-Language' => 'ru'];
        $this->write($this->line($t, '/', '198.51.0.0', self::CHROME, $lang));
        $this->assertSame(1, $this->k->collectStats()['requests']);
        // more is written to the old file, which is then renamed, and a new one begun
        $this->write($this->line($t + 10, '/be', '198.51.0.0', self::CHROME, $lang));
        rename($this->log, $this->dir . '/logs/access-2026-12-06T00-00-00.000-time.log');
        file_put_contents($this->log, $this->line($t + 20, '/en', '198.51.0.0', self::CHROME, $lang));
        $run = $this->k->collectStats();
        $this->assertSame([2, 0], [$run['requests'], $run['visits']], 'the rest of the old file and the new one, in the same visit');
        $this->assertSame(3, $this->op('stats.visits')['visits'][0]['pages']);
    }

    public function testALogOfAFileEachDayInTheCommonFormatIsReadOnFromDayToDay(): void
    {
        mkdir($this->dir . '/http/2026', 0777, true);
        $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false, 'forms_salt' => 'test-salt',
            'stats' => ['log' => $this->dir . '/http/*/http-*.log', 'timezone' => 'Europe/Warsaw']]));
        $line = fn (int $at, string $uri, string $ip, string $agent, string $end = '') => sprintf("example.test %s - - [%s] \"GET %s HTTP/2.0\" 200 1435 \"https://yandex.ru/%%22a b\" \"%s\" https 0.001%s\n",
            $ip, (new \DateTimeImmutable('@' . $at))->format('d/M/Y:H:i:s O'), $uri, $agent, $end);
        [$one, $two] = [$this->dir . '/http/2026/http-2026-01-01.log', $this->dir . '/http/2026/http-2026-01-02.log'];
        $t = $this->t0;
        file_put_contents($one, $line($t, '/en', '198.51.0.0', self::CHROME, ' "en-US,en;q=0.9"')
            . $line($t, '/en', '203.0.0.0', self::CHROME, ' "-"')               // says no language and loads nothing
            . $line($t, '/en', '203.0.1.0', self::IPHONE) . $line($t + 1, '/assets/site.css', '203.0.1.0', self::IPHONE)
            . $line($t, '/en', '66.249.0.0', self::BOT, ' "en"') . "not a line\n");
        $first = $k->collectStats();
        $this->assertSame([5, 2, 2], [$first['lines'], $first['visits'], $first['requests']]);
        $this->assertSame(0, $k->collectStats()['lines'], 'nothing is taken twice');
        $this->assertSame(['yandex.ru', 'Chrome'], array_values((array) $k->db->one("SELECT CASE WHEN referrer LIKE '%yandex.ru%' OR source_name LIKE 'Yandex%' THEN 'yandex.ru' ELSE referrer END r, browser FROM stat_visit ORDER BY id LIMIT 1")));

        // the day turns: the new file waits while the old one may still hold a line too young to take
        file_put_contents($one, $line($t + 60, '/en/contacts', '198.51.0.0', self::CHROME, ' "en"'), FILE_APPEND);
        file_put_contents($two, $line($t + 90, '/en', '198.51.0.0', self::CHROME, ' "en"'));
        $this->assertSame([1, 0], [($r = $k->collectStats())['requests'], $r['visits']]);
        touch($one, time() - 300);
        $this->assertSame([1, 0], [($r = $k->collectStats())['requests'], $r['visits']]);
        $this->assertSame(3, (int) $k->db->value("SELECT MAX(pages) FROM stat_visit"));

        // the hosting removes the file read last: the newer ones are read from their start
        rename($two, $this->dir . '/gone');
        file_put_contents($this->dir . '/http/2026/http-2026-01-03.log', $line($t + 120, '/en', '198.51.0.0', self::CHROME, ' "en"'));
        $this->assertSame(1, $k->collectStats()['requests']);
    }

    public function testACommonLogWithoutTheHostIsOfTheHostTheConfigurationNames(): void
    {
        $line = fn (int $at, string $uri, string $ip) => sprintf("%s - - [%s] \"GET %s HTTP/2.0\" 200 1435 \"-\" \"%s\"\n", $ip, (new \DateTimeImmutable('@' . $at))->format('d/M/Y:H:i:s O'), $uri, self::CHROME);
        $lines = $line($this->t0, '/en', '198.51.0.0') . $line($this->t0 + 1, '/assets/site.css', '198.51.0.0') . $line($this->t0, '/en', '203.0.0.0');
        $visits = function (array $stats) use ($lines): array {
            file_put_contents($log = $this->dir . '/' . count($stats) . '.log', $lines);
            $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var', 'sites_dir' => dirname(__DIR__) . '/examples/sites',
                'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false, 'forms_salt' => 'test-salt', 'stats' => ['log' => $log] + $stats]));
            return array_intersect_key($k->collectStats(), ['lines' => 0, 'visits' => 0]);
        };
        $this->assertSame(['lines' => 3, 'visits' => 0], $visits([]));
        $this->assertSame(['lines' => 3, 'visits' => 1], $visits(['host' => 'example.test']), 'the browser that loaded the styles');
    }

    public function testTheFirstRunTakesTheRotatedLogsTheHostingStillKeeps(): void
    {
        $lang = ['Accept-Language' => 'ru'];
        file_put_contents($this->dir . '/logs/access-old.log', $this->line($this->t0 - 86400, '/', '198.51.0.0', self::CHROME, $lang));
        touch($this->dir . '/logs/access-old.log', time() - 86400);
        $this->write($this->line($this->t0, '/', '198.51.0.0', self::CHROME, $lang));
        $this->assertSame(['visits' => 2, 'requests' => 2], array_intersect_key($this->k->collectStats(), ['visits' => 0, 'requests' => 0]));
    }

    public function testSearchPhrasesComeFromTheEnginesAndReplaceTheirDays(): void
    {
        $admin = new Actor('klucnik', 'administrator', 'klucnik');
        $put = fn (string $engine, array $rows, ?Actor $as = null) => $this->k->operations->run($this->site, $as ?? $admin, 'stats.phrases_put',
            ['engine' => $engine, 'from' => '2026-12-01', 'to' => '2026-12-03', 'rows' => $rows]);
        $put('google', [
            ['day' => '2026-12-01', 'phrase' => 'Адвокат Интерпол', 'page' => '/en/contacts', 'impressions' => 10, 'clicks' => 2, 'position' => 4],
            ['day' => '2026-12-02', 'phrase' => 'адвокат интерпол', 'page' => '/be', 'impressions' => 30, 'clicks' => 0, 'position' => 8],
            ['day' => '2026-12-09', 'phrase' => 'outside the days', 'impressions' => 1, 'clicks' => 1, 'position' => 1],
        ]);
        $put('yandex', [['day' => '2026-12-02', 'phrase' => 'адвокат интерпол', 'impressions' => 60, 'clicks' => 3, 'position' => 2.5]]);
        $all = $this->op('stats.phrases', ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $this->assertSame(['адвокат интерпол'], array_column($all['rows'], 'value'), 'one phrase whatever its letters, none outside the days');
        $r = $all['rows'][0];
        $this->assertSame([100, 5, ['google', 'yandex'], '/be'], [$r['impressions'], $r['clicks'], $r['engines'], $r['top']]);
        $this->assertEqualsWithDelta((10 * 4 + 30 * 8 + 60 * 2.5) / 100, $r['position'], 0.05, 'the position weighted by impressions');
        $this->assertSame(['google' => '2026-12-02', 'yandex' => '2026-12-02'], $all['latest']);
        $this->assertSame(['/en/contacts', '/be'], array_column($this->op('stats.phrases', ['from' => '2026-12-01', 'to' => '2026-12-31', 'by' => 'page'])['rows'], 'value'));
        // a later report of the same days replaces them
        $put('google', [['day' => '2026-12-02', 'phrase' => 'экстрадиция', 'page' => '/', 'impressions' => 5, 'clicks' => 1, 'position' => 3]]);
        $rows = $this->op('stats.phrases', ['from' => '2026-12-01', 'to' => '2026-12-31'])['rows'];
        $this->assertSame([['адвокат интерпол', 60], ['экстрадиция', 5]], array_map(fn ($r) => [$r['value'], $r['impressions']], $rows));
        $this->expectException(OperationError::class);
        $put('google', [], new Actor('m-1', 'trusted', 'claude'));
    }

    public function testClicksAreCountedWithTheVisitTheyWereMadeIn(): void
    {
        $t = $this->t0;
        $lang = ['Accept-Language' => 'en-US,en;q=0.9', 'Referer' => 'https://yandex.ru/'];
        $click = fn (int $at, string $query, string $ip = '198.51.0.0', int $status = 204) => $this->line($at, '/_ramonak/click?' . $query, $ip, self::CHROME, [], $status, 'POST');
        $lead = $this->send($t + 200, true);
        $this->write(
            $this->line($t, '/en/contacts', '198.51.0.0', self::CHROME, $lang),
            $click($t + 60, 'n=phone&p=%2Fen%2Fcontacts'),
            $click($t + 61, 'n=phone&p=%2Fen%2Fcontacts'),
            $click($t + 90, 'n=form-send%3Acontact&p=%2Fen%2Fcontacts'),
            $this->line($t + 200, '/_ramonak/form/contact', '198.51.0.0', self::CHROME, $lang, 303, 'POST'),
            // refused by the engine, of a name that is none, and of someone who opened no page
            $click($t + 91, 'n=email&p=%2Fen', '198.51.0.0', 400),
            $click($t + 92, 'n=%3Cb%3E&p=%2Fen'),
            $click($t + 93, 'n=email&p=%2Fen', '203.0.0.0'),
            // one page and a click hours later: the same visit, and not a bounce
            $this->line($t, '/en', '192.0.0.0', self::CHROME, $lang),
            $click($t + 3 * 3600, 'n=email&p=%2Fen', '192.0.0.0'),
            // one page and gone
            $this->line($t, '/en', '192.0.2.0', self::CHROME, $lang),
        );
        $this->k->collectStats();
        $all = ['from' => '2000-01-01'];
        $total = $this->op('stats.summary', $all)['total'];
        $this->assertSame([3, 4, 1], [$total['visits'], $total['clicks'], $total['leads']]);
        $this->assertEqualsWithDelta(1 / 3, $total['bounce_rate'], 0.001);
        $this->assertEqualsWithDelta(1 / 3, $total['lead_rate'], 0.001);
        $of = fn (string $dimension) => array_map(fn ($r) => [$r['value'], $r['clicks'], $r['visits']], $this->op('stats.breakdown', ['dimension' => $dimension] + $all)['rows']);
        $this->assertSame(['phone', 2, 1], $of('click')[0]);
        $this->assertEqualsCanonicalizing([['phone', 2, 1], ['form-send:contact', 1, 1], ['email', 1, 1]], $of('click'));
        $this->assertContains(['phone|/en/contacts', 2, 1], $of('click_page'));
        $source = $this->op('stats.breakdown', ['dimension' => 'source_name'] + $all)['rows'][0];
        $this->assertSame(['search|Yandex', 3, 0.333], [$source['value'], $source['visits'], $source['lead_rate']]);
        $visit = array_values(array_filter($this->op('stats.visits', $all)['visits'], fn ($v) => $v['leads'] === 1))[0];
        $this->assertSame(['page', 'click', 'click', 'click', 'lead'], array_column($visit['requests'], 'kind'));

        $ask = fn (string $method, string $query) => $this->k->handle(new Request($method, 'example.test', '/_ramonak/click', $query, [], '', true, '198.51.0.0'))->status;
        $this->assertSame([204, 400, 400, 400], [$ask('POST', 'n=phone&p=/en'), $ask('GET', 'n=phone&p=/en'), $ask('POST', 'n=<b>'), $ask('POST', '')]);

        $this->k->db->exec('UPDATE stat_visit SET started_at = 1, ended_at = 1');
        $this->k->stats->expire();
        $this->assertSame(0, (int) $this->k->db->value('SELECT COUNT(*) FROM stat_click'));
    }

    public function testSearchesOfTheSiteThatFoundNothingAreTold(): void
    {
        $lang = ['Accept-Language' => 'en-US,en;q=0.9'];
        foreach (['zzyzx quux', 'only a robot asked this'] as $q) {
            $this->k->handle(new Request('GET', 'example.test', '/en/search', 'q=' . urlencode($q), [], '', true, '198.51.0.0'));
        }
        // as old as the collector takes, just after the search answered
        $this->k->db->exec('UPDATE stat_nothing SET at = ?', [$this->t0]);
        $this->write(
            $this->line($this->t0, '/en/search?q=zzyzx+quux', '198.51.0.0', self::CHROME, $lang),
            $this->line($this->t0 + 5, '/en/search?q=contacts', '198.51.0.0', self::CHROME, $lang),
            $this->line($this->t0 + 6, '/en/search?q=only+a+robot+asked+this', '198.51.0.0', self::BOT, $lang),
        );
        $this->k->collectStats();
        $rows = $this->op('stats.breakdown', ['dimension' => 'search_empty', 'from' => '2000-01-01'])['rows'];
        $this->assertSame([['zzyzx quux', 1]], array_map(fn ($r) => [$r['value'], $r['visits']], $rows));
        $requests = $this->op('stats.visits', ['from' => '2000-01-01'])['visits'][0]['requests'];
        $this->assertSame([0, null], array_map(fn ($r) => $r['found'] ?? null, $requests));
    }

    public function testPagesReadByAiRobotsSlowPagesAndErrors(): void
    {
        $t = $this->t0;
        $gpt = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)';
        $asked = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot';
        $line = fn (int $at, string $uri, string $agent, int $status, ?float $s) => $this->line($at, $uri, '198.51.0.0', $agent, [], $status, 'GET', 'example.test', $s);
        $this->write(
            $line($t, '/en', $gpt, 200, 0.1), $line($t + 1, '/en', $gpt, 304, 0.001), $line($t + 2, '/be', $gpt, 200, 0.05), $line($t + 3, '/en', $asked, 200, 1.5),
            $line($t + 4, '/assets/site.css', $gpt, 200, 9.0), $line($t + 5, '/nowhere', $gpt, 404, 0.01),
            $line($t + 6, '/en', self::BOT, 500, 0.2), $line($t + 7, '/_ramonak/form/contact', self::CHROME, 503, null),
        );
        $this->assertSame(0, $this->k->collectStats()['visits']);
        $more = $line($t + 8, '/en', self::BOT, 502, 0.2);
        $this->write($more);
        $this->k->collectStats();

        $robots = $this->op('stats.robots', ['from' => '2000-01-01']);
        $day = $this->k->stats->day($t);
        $this->assertSame([['robot' => 'GPTBot', 'purpose' => 'train', 'requests' => 3, 'pages' => 2, 'last_day' => $day], ['robot' => 'ChatGPT-User', 'purpose' => 'asked', 'requests' => 1, 'pages' => 1, 'last_day' => $day]],
            array_map(fn ($r) => array_merge(array_flip(['robot', 'purpose', 'requests', 'pages', 'last_day']), $r), $robots['robots']));
        $this->assertSame(['/en' => 3, '/be' => 1], array_column($robots['pages'], 'requests', 'path'));

        $health = $this->op('stats.health', ['from' => '2000-01-01']);
        $this->assertSame(['timed' => 3, 'average_ms' => 550, 'slow' => 1, 'errors' => 3], $health['total']);
        $this->assertSame(['path' => '/en', 'requests' => 2, 'average_ms' => 800, 'max_ms' => 1500, 'slow' => 1], $health['slowest'][0]);
        $errors = array_column($health['errors'], null, 'path');
        $this->assertSame([2, 502, $t + 8], [$errors['/en']['errors'], $errors['/en']['last_status'], $errors['/en']['last_at']]);
        $this->assertSame(1, $errors['/_ramonak/form/contact']['errors']);
    }

    public function testReportsCheckTheirInput(): void
    {
        foreach ([['stats.breakdown', ['dimension' => 'password']], ['stats.summary', ['from' => '2026-13-01']], ['stats.summary', ['from' => '2026-12-06', 'to' => '2026-12-01']]] as [$op, $input]) {
            try {
                $this->op($op, $input);
                $this->fail($op . ' took ' . json_encode($input));
            } catch (OperationError $e) {
                $this->assertSame('input_invalid', $e->error);
            }
        }
        $this->assertSame(30, count($this->op('stats.summary')['days']), 'the last 30 days by default, empty ones too');
    }

    public function testWhoAVisitorIsIsReadFromTheHeadersAlone(): void
    {
        $this->assertTrue(Classify::robot(self::BOT));
        $this->assertTrue(Classify::robot('curl/8.5.0'));
        $this->assertTrue(Classify::robot(''));
        $this->assertFalse(Classify::robot(self::YANDEX));
        $this->assertSame(['device' => 'smartphone', 'os' => 'Android', 'browser' => 'Yandex Browser'], Classify::agent(self::YANDEX));
        $this->assertSame(['device' => 'tablet', 'os' => 'iOS', 'browser' => 'Safari'],
            Classify::agent('Mozilla/5.0 (iPad; CPU OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
        $own = ['example.test', 'www.example.test'];
        $this->assertSame('Google', Classify::source('', 'android-app://com.google.android.googlequicksearchbox/', $own)['source_name']);
        $this->assertSame(['ai', 'ChatGPT'], array_values(array_slice(Classify::source('', 'https://chatgpt.com/', $own), 0, 2)));
        $this->assertSame(['website', 'news.example.org', 'news.example.org/a'], array_values(array_slice(Classify::source('', 'https://news.example.org/a?secret=1', $own), 0, 3)));
        $this->assertSame('direct', Classify::source('', 'https://www.example.test/en', $own)['source']);
        $this->assertSame('direct', Classify::source('', 'https://vynik.example.test/', [...$own, 'vynik.example.test'])['source']);
        $this->assertSame(['campaign', 'Yandex Direct'], array_values(array_slice(Classify::source('yclid=123', 'https://yandex.ru/', $own), 0, 2)));
        $this->assertSame('call [number] or 12-34', Classify::mask('call 48 123 456 789 or 12-34'));
    }

    public function testACountryIsFoundInAMaxMindDatabase(): void
    {
        $file = (string) getenv('RAMONAK_TEST_MMDB');
        if ($file === '' || !is_file($file)) {
            $this->markTestSkipped('RAMONAK_TEST_MMDB names no database of countries');
        }
        $geo = GeoIp::open($file);
        $this->assertNotNull($geo);
        $this->assertSame('DE', $geo->country('85.214.0.0'));
        $this->assertSame('US', $geo->country('8.8.0.0'));
        $this->assertSame('', $geo->country('10.0.0.0'));
        $this->assertSame('', $geo->country('not an address'));
    }
}
