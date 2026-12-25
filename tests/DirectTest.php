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
use Ramonak\Site;

/** Visits a site counts itself (site.json visits: true), without an access log. */
final class DirectTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const IP = '198.51.100.77';

    private string $dir;
    private string $ip = self::IP;
    private Kernel $k;
    private Site $site;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-direct-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/sites', 0777, true);
        exec('cp -r ' . escapeshellarg(dirname(__DIR__) . '/examples/sites/example') . ' ' . escapeshellarg($this->dir . '/sites/example'));
        $file = $this->dir . '/sites/example/site.json';
        file_put_contents($file, json_encode(['visits' => true] + json_decode((string) file_get_contents($file), true)));
        $this->k = $this->kernel([]);
        $this->k->migrate();
        $this->site = $this->k->sites->sync('example');
        $actor = new Actor('m-1', 'trusted', 'claude');
        foreach (['home' => '/en', 'contacts' => '/en/contacts'] as $item => $path) {
            $this->k->operations->run($this->site, $actor, 'content.create', ['item' => $item, 'kind' => $item === 'home' ? 'home' : 'page', 'lang' => 'en', 'path' => $path]);
            $this->k->operations->run($this->site, $actor, 'content.save', ['item' => $item, 'lang' => 'en', 'publish' => true, 'fields' => ['title' => $item, 'body' => '<p>Text</p>']]);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function kernel(array $stats): Kernel
    {
        $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => $this->dir . '/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false, 'forms_salt' => 'test-salt', 'stats' => $stats]));
        $k->mailer = new class extends Mailer {
            public function send(array $to, string $subject, string $body, ?string $replyTo = null): void {}
        };
        return $k;
    }

    private function post(string $path, array $query, array $headers = [], string $body = ''): int
    {
        return $this->k->handle(new Request('POST', 'example.test', $path, http_build_query($query),
            $headers + ['user-agent' => self::CHROME, 'origin' => 'https://example.test'], $body, true, $this->ip))->status;
    }

    private function send(bool $person): void
    {
        $data = ['_back' => '/en/contacts', 'name' => 'Anna', 'contact' => 'anna@example.org', 'message' => 'Hello', 'consent' => 'on', 'website' => '',
            '_ticket' => $person ? Forms::ticket('test-salt', 'example', 'contact', time() - 60) : ''];
        $this->assertSame(303, $this->post('/_ramonak/form/contact', [], [], http_build_query($data)));
    }

    /** @return list<array<string,mixed>> */
    private function visits(): array
    {
        return $this->k->operations->run($this->site, new Actor('m-1', 'staff', 'claude'), 'stats.visits', ['from' => '2000-01-01'])['visits'];
    }

    public function testAPageOfSuchASiteTellsThatItWasOpened(): void
    {
        $page = $this->k->handle(new Request('GET', 'example.test', '/en', ''))->body;
        $this->assertSame(1, preg_match_all('~<script src="/_ramonak/seen\.js\?v=[0-9a-f]{10}" defer></script>~', $page));
        $this->assertSame(200, $this->k->handle(new Request('GET', 'example.test', '/_ramonak/seen.js', ''))->status);
    }

    public function testAVisitIsKeptWithItsSourceAndPathAndNothingOfThePerson(): void
    {
        $this->assertSame(204, $this->post('/_ramonak/seen', ['p' => '/en', 'r' => 'https://blog.example.net/post?user=anna#x', 'gclid' => '']));
        $this->assertSame(204, $this->post('/_ramonak/seen', ['p' => '/en/contacts']));
        $this->assertSame(204, $this->post('/_ramonak/click', ['n' => 'phone', 'p' => '/en/contacts']));
        $this->send(true);
        $this->send(false);
        $visits = $this->visits();
        $this->assertCount(1, $visits);
        $v = $visits[0];
        $this->assertSame(['website', 'blog.example.net', 'blog.example.net/post', 'desktop', 'Windows', 'Chrome', 'en', 2, 1],
            [$v['source'], $v['source_name'], $v['referrer'], $v['device'], $v['os'], $v['browser'], $v['lang'], $v['pages'], $v['leads']]);
        $this->assertEqualsCanonicalizing(['page', 'page', 'click', 'lead'], array_column($v['requests'], 'kind'));
        $kept = json_encode([$this->k->db->all('SELECT * FROM stat_visit'), $this->k->db->all('SELECT * FROM stat_hit')]);
        foreach ([self::IP, 'Mozilla', 'anna', 'user='] as $not) {
            $this->assertStringNotContainsString($not, $kept);
        }
        $this->assertSame(0, (int) $this->k->db->value('SELECT COUNT(*) FROM stat_hit WHERE entry_id IS NOT NULL'), 'no link to the message');
        $this->assertSame(2, (int) $this->k->db->value('SELECT COUNT(*) FROM form_entry'));
        $run = $this->k->collectStats();
        $this->assertSame(1, $run['days_summed'], 'the days are summed without any log');
        $rows = $this->k->operations->run($this->site, new Actor('m-1', 'staff', 'claude'), 'stats.breakdown', ['dimension' => 'entry'])['rows'];
        $this->assertSame([['/en', 1, 1]], array_map(fn ($r) => [$r['value'], $r['visits'], $r['leads']], $rows));
    }

    public function testAnAddressChangedWithinItsNetworkKeepsTheVisit(): void
    {
        foreach (['198.51.7.1', '::ffff:198.51.9.9', '2001:db8:1:2::1', '2001:db8:1:3::9', '203.0.113.5'] as $this->ip) {
            $this->post('/_ramonak/seen', ['p' => '/en']);
        }
        $this->assertSame([1, 2, 2], array_column($this->visits(), 'pages'));
    }

    public function testASettingChangedIsSeenAtOnceWhateverTheCompiledSiteHolds(): void
    {
        $this->k->sites->byKey('example');
        $file = $this->dir . '/sites/example/site.json';
        file_put_contents($file, json_encode(['visits' => false] + json_decode((string) file_get_contents($file), true)));
        clearstatcache();
        $this->assertFalse($this->kernel([])->sites->byKey('example')->declaration['visits']);
    }

    public function testAMessageIsNotDatedByItsVisit(): void
    {
        $this->post('/_ramonak/seen', ['p' => '/en/contacts']);
        $this->k->db->exec('UPDATE stat_visit SET started_at = started_at - 600, ended_at = ended_at - 600');
        $this->k->db->exec('UPDATE stat_hit SET at = at - 600');
        $this->post('/_ramonak/click', ['n' => 'form-send:contact', 'p' => '/en/contacts']);
        $this->send(true);
        $visit = $this->visits()[0];
        $this->assertSame([$visit['started_at']], array_values(array_unique(array_column($visit['requests'], 'at'))));
        $this->assertSame($visit['started_at'], $visit['ended_at']);
    }

    public function testAnAdIsKnownByItsMarkAndACampaignByItsTags(): void
    {
        $this->post('/_ramonak/seen', ['p' => '/en', 'yclid' => '1', 'r' => 'https://yandex.ru/']);
        $this->assertSame(['campaign', 'Yandex Direct'], [$this->visits()[0]['source'], $this->visits()[0]['source_name']]);
        $this->k->db->exec("UPDATE stat_visit SET client = ''");
        $this->post('/_ramonak/seen', ['p' => '/en', 'utm_source' => 'letter', 'utm_campaign' => 'winter']);
        $this->assertSame(['letter', 'winter'], [$this->visits()[0]['source_name'], $this->visits()[0]['campaign']]);
    }

    public function testRobotsOtherSitesAndUnknownPagesAreNotCounted(): void
    {
        $this->assertSame(204, $this->post('/_ramonak/seen', ['p' => '/en'], ['user-agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']));
        $this->assertSame(400, $this->post('/_ramonak/seen', ['p' => '/en'], ['origin' => 'https://other.test']));
        $this->assertSame(400, $this->post('/_ramonak/seen', ['p' => '/en/no-such-page']));
        $this->assertSame(400, $this->post('/_ramonak/seen', ['p' => ['/en']]));
        $this->assertSame(400, $this->k->handle(new Request('GET', 'example.test', '/_ramonak/seen', 'p=/en', ['user-agent' => self::CHROME]))->status);
        $this->assertSame([], $this->visits());
    }

    public function testASearchThatFoundNothingIsTold(): void
    {
        $this->k->handle(new Request('GET', 'example.test', '/en/search', 'q=zzyzx+quux'));
        $this->post('/_ramonak/seen', ['p' => '/en/search', 's' => 'zzyzx quux']);
        $request = $this->visits()[0]['requests'][0];
        $this->assertSame(['search', 'zzyzx quux', 0], [$request['kind'], $request['detail'], $request['found'] ?? null]);
    }

    public function testTheNextDayTheSameVisitorIsAnother(): void
    {
        $this->post('/_ramonak/seen', ['p' => '/en']);
        $key = (string) file_get_contents($this->dir . '/var/visit-key');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir . '/var/visit-key')), -4));
        $this->post('/_ramonak/seen', ['p' => '/en']);
        $this->assertCount(1, $this->visits());
        // yesterday's key
        file_put_contents($this->dir . '/var/visit-key', '2020-01-01' . substr($key, 10));
        $this->post('/_ramonak/seen', ['p' => '/en']);
        $this->assertCount(2, $this->visits());
        $this->assertStringNotContainsString(substr($key, 11), (string) file_get_contents($this->dir . '/var/visit-key'), 'the old key is gone');
        $this->k->collectStats();
        $this->assertSame(2, (int) $this->k->db->value("SELECT COUNT(*) FROM stat_visit WHERE client <> ''"), 'today they still join');
        $this->k->db->exec("UPDATE stat_visit SET day = '2020-01-01'");
        $this->k->collectStats();
        $this->assertSame(0, (int) $this->k->db->value("SELECT COUNT(*) FROM stat_visit WHERE client <> ''"));
    }

    public function testTheLogOfSuchASiteTellsNoVisits(): void
    {
        $log = $this->dir . '/access.log';
        $line = fn (string $agent, int $status) => json_encode(['ts' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'status' => $status, 'duration' => 0.2, 'request' => ['client_ip' => '198.51.0.0',
            'method' => 'GET', 'host' => 'example.test', 'uri' => '/en', 'headers' => ['User-Agent' => [$agent], 'Accept-Language' => ['en']]]]) . "\n";
        file_put_contents($log, $line(self::CHROME, 200) . $line('GPTBot/1.0', 200) . $line(self::CHROME, 500));
        $k = $this->kernel(['log' => $log]);
        $run = $k->collectStats();
        $this->assertSame([3, 0], [$run['lines'], $run['visits']]);
        $reader = new Actor('m-1', 'staff', 'claude');
        $this->assertSame('GPTBot', $k->operations->run($this->site, $reader, 'stats.robots', ['from' => '2000-01-01'])['robots'][0]['robot']);
        $this->assertSame(1, $k->operations->run($this->site, $reader, 'stats.health', ['from' => '2000-01-01'])['total']['errors']);
    }
}
