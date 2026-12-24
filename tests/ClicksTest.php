<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;

/** The script of clicks: on the pages of a site that asks for it, or on a page with a marked element, once. */
final class ClicksTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-clicks-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/sites', 0777, true);
        exec('cp -r ' . escapeshellarg(dirname(__DIR__) . '/examples/sites/example') . ' ' . escapeshellarg($this->dir . '/sites/example'));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function home(string $body, bool $asked = false): string
    {
        $file = $this->dir . '/sites/example/site.json';
        file_put_contents($file, json_encode(['clicks' => $asked] + json_decode((string) file_get_contents($file), true)));
        $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/' . bin2hex(random_bytes(4)) . '.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => $this->dir . '/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false, 'forms_salt' => 'test-salt']));
        $k->migrate();
        $site = $k->sites->sync('example');
        $actor = new Actor('m-1', 'trusted', 'claude');
        $k->operations->run($site, $actor, 'content.create', ['item' => 'home', 'kind' => 'home', 'lang' => 'ru', 'path' => '/']);
        $k->operations->run($site, $actor, 'content.save', ['item' => 'home', 'lang' => 'ru', 'publish' => true, 'fields' => ['title' => 'Бюро', 'body' => $body]]);
        return $k->handle(new Request('GET', 'example.test', '/', ''))->body;
    }

    public function testAPageGetsTheScriptOnlyWhereClicksAreCounted(): void
    {
        $phone = '<p><a href="tel:+48000000000">Позвонить</a></p>';
        $this->assertStringNotContainsString('clicks.js', $this->home($phone));
        $this->assertStringNotContainsString('clicks.js', $this->home('<p>data-click="phone" is how a click is marked</p>'));
        $asked = $this->home($phone, true);
        $this->assertSame(1, preg_match_all('~<script src="/_ramonak/clicks\.js\?v=[0-9a-f]{10}" defer data-contacts></script>~', $asked));
    }

    public function testAMarkedElementBringsTheScriptByItself(): void
    {
        $marked = $this->home('<p><a href="/en" data-click="price">Цены</a></p>');
        $this->assertSame(1, preg_match_all('~<script src="/_ramonak/clicks\.js\?v=[0-9a-f]{10}" defer></script>~', $marked), $marked);
    }
}
