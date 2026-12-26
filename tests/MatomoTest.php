<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\Site;
use Ramonak\Stats\Matomo;

/** A Matomo of the owner beside the engine's own count (site.json matomo). */
final class MatomoTest extends TestCase
{
    private const AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';

    private string $dir;
    private Kernel $k;
    private Site $site;
    /** @var list<array{string,array<string,mixed>}> */
    private array $sent = [];
    private array $answer = [200, '{"status":"success","tracked":1,"invalid":0}'];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-matomo-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/sites', 0777, true);
        exec('cp -r ' . escapeshellarg(dirname(__DIR__) . '/examples/sites/example') . ' ' . escapeshellarg($this->dir . '/sites/example'));
        $this->declare(['visits' => true, 'matomo' => ['url' => 'https://stats.example.org/', 'site' => 3, 'dimension' => 1]]);
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var', 'csp' => 'enforce',
            'sites_dir' => $this->dir . '/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false, 'matomo' => ['example' => 'secret-token']]));
        $this->k->migrate();
        $this->site = $this->k->sites->sync('example');
        $this->k->matomo->post = function (string $url, string $body): array {
            $this->sent[] = [$url, json_decode($body, true)];
            return $this->answer;
        };
        $actor = new Actor('m-1', 'trusted', 'claude');
        $this->k->operations->run($this->site, $actor, 'content.create', ['item' => 'home', 'kind' => 'home', 'lang' => 'en', 'path' => '/en']);
        $this->k->operations->run($this->site, $actor, 'content.save', ['item' => 'home', 'lang' => 'en', 'publish' => true, 'fields' => ['title' => 'Home', 'body' => '<p>Text</p>']]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function declare(array $more): void
    {
        $file = $this->dir . '/sites/example/site.json';
        file_put_contents($file, json_encode($more + json_decode((string) file_get_contents($file), true)));
    }

    private function post(string $path, array $query = [], string $origin = 'https://example.test'): int
    {
        return $this->k->handle(new Request('POST', 'example.test', $path, http_build_query($query),
            ['user-agent' => self::AGENT, 'origin' => $origin], '', true, '198.51.100.77'))->status;
    }

    private function ended(): void
    {
        $this->k->db->exec('UPDATE stat_visit SET started_at = started_at - 3600, ended_at = ended_at - 3600');
    }

    public function testThePageAsksForItLastAndItsPolicyLetsInThatScriptAlone(): void
    {
        $page = $this->k->handle(new Request('GET', 'example.test', '/en', ''));
        $this->assertMatchesRegularExpression('~seen\.js\?v=\w+" defer></script>\s*<script src="/_ramonak/matomo\.js\?v=\w+" defer data-matomo="https://stats\.example\.org" data-site="3"></script>\s*</body>~', $page->body);
        $this->assertStringNotContainsString('stats.example.org', explode('</head>', $page->body)[0], 'nothing in the head');
        $policy = $page->headers['Content-Security-Policy'];
        $this->assertMatchesRegularExpression("~script-src 'self' [^;]*https://stats\.example\.org/matomo\.js[ ;]~", $policy);
        $this->assertStringContainsString("connect-src 'self' https://stats.example.org/matomo.php;", $policy);
        $this->assertStringContainsString('trusted-types ramonak-matomo', $policy);
        $this->assertSame(200, $this->k->handle(new Request('GET', 'example.test', '/_ramonak/matomo.js', ''))->status);
        $this->assertStringNotContainsString('secret-token', $page->body);
    }

    public function testAVisitItCountedIsNotToldAgain(): void
    {
        $this->assertSame(204, $this->post('/_ramonak/seen', ['p' => '/en']));
        $this->assertSame(400, $this->post('/_ramonak/measured', [], 'https://elsewhere.test'));
        $this->assertSame(204, $this->post('/_ramonak/measured'));
        $this->ended();
        $this->k->collectStats();
        $this->assertSame([], $this->sent);
    }

    public function testAVisitItDidNotCountIsToldOnceWithTheLeast(): void
    {
        $this->post('/_ramonak/seen', ['p' => '/en', 'r' => 'https://www.google.com/']);
        $this->post('/_ramonak/seen', ['p' => '/en']);
        $this->k->collectStats();
        $this->assertSame([], $this->sent, 'not before it has ended');
        $this->ended();
        $this->assertSame(1, $this->k->collectStats()['matomo_told']);
        $this->k->collectStats();
        $this->assertCount(1, $this->sent, 'once');
        [$url, $body] = $this->sent[0];
        $this->assertSame(['https://stats.example.org/matomo.php', 'secret-token'], [$url, $body['token_auth']]);
        $this->assertCount(2, $body['requests']);
        parse_str(ltrim($body['requests'][0], '?'), $first);
        parse_str(ltrim($body['requests'][1], '?'), $second);
        $this->assertSame(['3', 'https://example.test/en', 'https://google.com', Matomo::TOLD, '0.0.0.0', ''],
            [$first['idsite'], $first['url'], $first['urlref'], $first['dimension1'], $first['cip'], $first['ua']]);
        $this->assertSame($first['cid'], $second['cid'], 'one visit');
        $this->assertArrayNotHasKey('urlref', $second);
        $this->assertStringNotContainsString('198.51', json_encode($body));
        $this->assertStringNotContainsString('Firefox', json_encode($body));
    }

    public function testARefusedVisitIsToldLaterAndASilenceIsNotRepeated(): void
    {
        $this->post('/_ramonak/seen', ['p' => '/en']);
        $this->ended();
        $log = ini_set('error_log', '/dev/null');
        try {
            $this->answer = [503, ''];
            $this->k->collectStats();
            $this->answer = [0, ''];
            $this->k->collectStats();
            $this->k->collectStats();
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertCount(2, $this->sent);
    }

    public function testAVisitOfBeforeIsNotToldAndASettingThatNamesNoneIsRefused(): void
    {
        $this->declare(['visits' => true, 'matomo' => null]);
        $this->site = $this->k->sites->sync('example');
        $this->post('/_ramonak/seen', ['p' => '/en']);
        $this->declare(['visits' => true, 'matomo' => ['url' => 'https://stats.example.org', 'site' => 3]]);
        $this->k->sites->sync('example');
        $this->ended();
        $this->k->collectStats();
        $this->assertSame([], $this->sent);
        foreach ([['url' => 'http://stats.example.org', 'site' => 3], ['url' => 'https://stats.example.org" x="', 'site' => 3], ['url' => 'https://stats.example.org', 'site' => '3']] as $wrong) {
            $this->declare(['visits' => true, 'matomo' => $wrong]);
            try {
                Matomo::of($this->k->sites->sync('example'));
                $this->fail('refused: ' . json_encode($wrong));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('matomo', $e->getMessage());
            }
        }
    }
}
