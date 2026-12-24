<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Http\Response;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\Site;
use Ramonak\Vynik\Pass;
use Ramonak\Vynik\Vynik;

/** vynik.example.test: the login through Klucnik's pass, the session until revoked, the pages, Klucnik asked again. */
final class VynikTest extends TestCase
{
    private const KEY = 'a-bridge-key-of-the-example-site-for-tests-0123456789';
    private const HOST = 'vynik.example.test';

    private string $dir;
    private Kernel $k;
    private Site $site;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-vynik-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/logs', 0777, true);
        $at = (new \DateTimeImmutable('yesterday 10:00', new \DateTimeZone('Europe/Warsaw')))->getTimestamp();
        $line = fn (int $t, string $uri, string $ip, string $referer = '') => json_encode(['ts' => date('c', $t), 'status' => 200,
            'request' => ['client_ip' => $ip, 'method' => 'GET', 'host' => 'example.test', 'uri' => $uri,
                'headers' => ['User-Agent' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'],
                    'Accept-Language' => ['ru'], 'Referer' => [$referer]]]], JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents($this->dir . '/logs/access.log', $line($at, '/', '198.51.0.0', 'https://yandex.ru/') . $line($at + 30, '/en', '198.51.0.0')
            . $line($at + 600, '/be', '203.0.0.0', 'https://chatgpt.com/'));
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false,
            'bridge' => ['example' => self::KEY], 'vynik' => ['klucnik' => 'https://klucnik.example.org'],
            'stats' => ['log' => $this->dir . '/logs/access.log', 'timezone' => 'Europe/Warsaw']]));
        $this->k->migrate();
        $this->site = $this->k->sites->sync('example');
        $this->k->collectStats();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function get(string $path, string $query = '', array $headers = [], string $method = 'GET', string $host = self::HOST): Response
    {
        return $this->k->handle(new Request($method, $host, $path, $query, $headers + ['accept-language' => 'ru'], '', true, '192.0.2.1'));
    }

    private function pass(array $over = []): string
    {
        return Pass::make(self::KEY, $over + ['site' => 'example', 'host' => self::HOST, 'member' => 'm-7', 'name' => 'Anna', 'exp' => time() + 60]);
    }

    private static function cookieOf(Response $r, string $name): ?string
    {
        return preg_match('/^' . preg_quote($name, '/') . '=([^;]*)/', (string) ($r->headers['Set-Cookie'] ?? ''), $m) ? $m[1] : null;
    }

    /** A browser that asked Klucnik and came back with its pass: the session's cookie. */
    private function enter(): string
    {
        $login = $this->get('/');
        $state = (string) self::cookieOf($login, Vynik::STATE);
        $in = $this->get('/_vynik/enter', 'pass=' . $this->pass(['state' => $state]), ['cookie' => Vynik::STATE . '=' . $state]);
        $this->assertSame(303, $in->status);
        return Vynik::COOKIE . '=' . self::cookieOf($in, Vynik::COOKIE);
    }

    public function testAStrangerIsSentToKlucnik(): void
    {
        $r = $this->get('/');
        $this->assertSame(200, $r->status);
        $state = self::cookieOf($r, Vynik::STATE);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $state);
        $this->assertStringContainsString('https://klucnik.example.org/vynik/enter?site=example&amp;host=vynik.example.test&amp;state=' . $state, $r->body);
        $this->assertStringContainsString("default-src 'none'", $r->headers['Content-Security-Policy']);
        $this->assertSame(['noindex, nofollow', 'no-referrer', 'private, no-store'], [$r->headers['X-Robots-Tag'], $r->headers['Referrer-Policy'], $r->headers['Cache-Control']]);
        $this->assertStringNotContainsString('<script', $r->body);
        foreach (['/visits', '/countries', '/_vynik/leave'] as $path) {
            $this->assertStringContainsString('Войти через Ключницу', $this->get($path)->body, $path . ' shows nothing without a session');
        }
    }

    public function testAPassIsTakenOnceByTheBrowserThatAskedForIt(): void
    {
        $login = $this->get('/');
        $state = (string) self::cookieOf($login, Vynik::STATE);
        $cookie = ['cookie' => Vynik::STATE . '=' . $state];
        $refused = [
            'another host' => $this->pass(['state' => $state, 'host' => 'vynik.other.test']),
            'another site' => $this->pass(['state' => $state, 'site' => 'other']),
            'out of date' => $this->pass(['state' => $state, 'exp' => time() - 5]),
            'too long' => $this->pass(['state' => $state, 'exp' => time() + 3600]),
            'another browser' => $this->pass(['state' => str_repeat('0', 32)]),
            'another key' => Pass::make(str_repeat('k', 40), ['site' => 'example', 'host' => self::HOST, 'member' => 'm-7', 'state' => $state, 'exp' => time() + 60]),
            'changed' => (string) preg_replace('/^[^.]+/', rtrim(strtr(base64_encode('{"v":1,"site":"example","host":"vynik.example.test","member":"m-1","exp":' . (time() + 60) . '}'), '+/', '-_'), '='), $this->pass(['state' => $state])),
        ];
        foreach ($refused as $why => $pass) {
            $r = $this->get('/_vynik/enter', 'pass=' . $pass, $cookie);
            $this->assertSame(403, $r->status, $why);
            $this->assertNull(self::cookieOf($r, Vynik::COOKIE), $why);
        }
        // what a browser asks by itself meanwhile, and the login page asked again, keep the state it signs in with
        // the site's icon where the host can draw it, else the login page; the state stays the same either way
        $this->assertContains(self::cookieOf($this->get('/favicon.ico', '', $cookie), Vynik::STATE), [null, $state]);
        $this->assertSame($state, self::cookieOf($this->get('/', '', $cookie), Vynik::STATE));
        $this->assertSame("User-agent: *\nDisallow: /\n", $this->get('/robots.txt')->body);
        $pass = $this->pass(['state' => $state]);
        $this->assertSame(303, $this->get('/_vynik/enter', 'pass=' . $pass, $cookie)->status);
        $this->assertSame(403, $this->get('/_vynik/enter', 'pass=' . $pass, $cookie)->status, 'taken once');
        // a pass without state (bin/ramonak vynik:pass) is taken by any browser
        $this->assertSame(303, $this->get('/_vynik/enter', 'pass=' . $this->pass())->status);
    }

    public function testTheStatisticsArePagesWithNoScript(): void
    {
        $cookie = ['cookie' => $this->enter()];
        $home = $this->get('/', '', $cookie);
        $this->assertSame(200, $home->status);
        $this->assertStringContainsString('<svg class="chart"', $home->body);
        $this->assertStringContainsString('Yandex · поиск', $home->body);
        $this->assertStringNotContainsString('<script', $home->body);
        $this->assertStringContainsString('Max-Age=' . Vynik::LIFETIME, $home->headers['Set-Cookie'], 'the cookie given again on every page');
        $visits = $this->get('/visits', 'days=7', $cookie);
        $this->assertStringContainsString('ChatGPT · ии-помощники', $visits->body);
        $this->assertStringContainsString('https://example.test/en', $visits->body);
        $this->assertStringContainsString('Поисковые фразы', $home->body);
        $this->assertSame(200, $this->get('/phrases', 'by=page', $cookie)->status);
        foreach ([...array_keys(Vynik::REPORTS), 'clicks', 'ai-robots', 'health'] as $slug) {
            $this->assertSame(200, $this->get('/' . $slug, 'from=2000-01-01&to=2099-12-31', $cookie)->status, $slug);
        }
        $this->assertSame(404, $this->get('/nowhere', '', $cookie)->status);
        $this->assertSame(404, $this->get('/', 'from=2026-13-01&to=2026-12-31', $cookie)->status, 'a day that is none');
        $english = $this->get('/', '', ['accept-language' => 'en-GB,en;q=0.9'] + $cookie);
        $this->assertStringContainsString('Visits log', $english->body);
        // leaving ends the session on the site, whatever the browser keeps
        $this->assertSame(303, $this->get('/_vynik/leave', '', $cookie, 'POST')->status);
        $this->assertStringContainsString('Войти через Ключницу', $this->get('/', '', $cookie)->body);
    }

    public function testKlucnikEndsSessionsByRevokingOrNoLongerAllowing(): void
    {
        $cookie = ['cookie' => $this->enter()];
        $admin = new Actor('klucnik', 'administrator', 'klucnik');
        $this->assertSame('m-7', $this->k->operations->run($this->site, $admin, 'vynik.sessions', [])['sessions'][0]['member']);
        $this->assertSame(1, $this->k->operations->run($this->site, $admin, 'vynik.revoke', ['member' => 'm-7'])['revoked']);
        $this->assertStringContainsString('Войти через Ключницу', $this->get('/', '', $cookie)->body);

        $cookie = ['cookie' => $this->enter()];
        $this->assertSame(['asked' => 0, 'revoked' => 0], $this->k->recheckVynik(fn () => $this->fail('asked too soon'))['example']);
        $this->k->db->exec('UPDATE vynik_session SET checked_at = ?', [time() - 7 * 3600]);
        $this->assertSame(['error' => 'klucnik_gave_no_answer'], $this->k->recheckVynik(fn () => null)['example'], 'no answer ends nothing');
        $this->assertSame(['asked' => 1, 'revoked' => 0], $this->k->recheckVynik(fn (string $site, array $members) => $members)['example']);
        $this->assertSame(200, $this->get('/', '', $cookie)->status);
        $this->k->db->exec('UPDATE vynik_session SET checked_at = ?', [time() - 7 * 3600]);
        $this->assertSame(['asked' => 1, 'revoked' => 1], $this->k->recheckVynik(fn () => [])['example']);
        $this->assertStringContainsString('Войти через Ключницу', $this->get('/', '', $cookie)->body);
    }

    public function testOnlyTheSitesOwnDomainsHaveVynik(): void
    {
        $this->assertSame(404, $this->get('/', '', [], 'GET', 'vynik.www.example.test')->status, 'an alias has none');
        $this->assertSame(404, $this->get('/', '', [], 'GET', 'vynik.nowhere.test')->status);
    }

    public function testARedirectKeepsTheQueryOfTheRequest(): void
    {
        $this->k->operations->run($this->site, new Actor('m-1', 'trusted', 'claude'), 'redirect.set', ['path' => '/old', 'target' => '/en']);
        $r = $this->get('/old', 'utm_source=newsletter', [], 'GET', 'example.test');
        $this->assertSame('https://example.test/en?utm_source=newsletter', $r->headers['Location']);
    }
}
