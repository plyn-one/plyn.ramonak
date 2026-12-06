<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Media\Icons;
use Ramonak\Operation\Actor;
use Ramonak\Site;

/** A site's icons from the one SVG it declares: the files at the root of its host, the manifest, the links of its pages. */
final class IconsTest extends TestCase
{
    private string $dir;
    private Kernel $k;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-icons-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false]));
        $this->k->migrate();
        $this->k->sites->sync('example');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function get(string $path): \Ramonak\Http\Response
    {
        return $this->k->handle(new Request('GET', 'example.test', $path, ''));
    }

    public function testTheSvgAndTheManifestAndTheLinksOfAPage(): void
    {
        $svg = $this->get('/icon.svg');
        $this->assertSame(200, $svg->status);
        $this->assertSame('image/svg+xml', $svg->headers['Content-Type']);
        $this->assertStringStartsWith('<svg', $svg->body);
        $manifest = $this->get('/manifest.webmanifest');
        $this->assertSame('application/manifest+json', $manifest->headers['Content-Type']);
        $m = json_decode($manifest->body, true);
        $this->assertSame('Пример', $m['name']);
        $this->assertSame('#1f5f8b', $m['background_color']);
        $this->assertSame(['192x192', '512x512', '512x512'], array_column($m['icons'], 'sizes'));
        $this->assertSame('maskable', $m['icons'][2]['purpose']);
        $site = $this->k->sites->byKey('example');
        $version = Icons::version($site);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{10}$/', (string) $version);
        $this->k->operations->run($site, new Actor('m-1', 'davierany', 'claude'), 'content.create', ['item' => 'home', 'kind' => 'home', 'lang' => 'ru', 'path' => '/']);
        $this->k->operations->run($site, new Actor('m-1', 'davierany', 'claude'), 'content.save', ['item' => 'home', 'lang' => 'ru', 'publish' => true, 'fields' => ['title' => 'Бюро']]);
        $page = $this->get('/')->body;
        foreach (["/favicon.ico?v={$version}", "/icon.svg?v={$version}", "/apple-touch-icon.png?v={$version}", "/manifest.webmanifest?v={$version}"] as $link) {
            $this->assertStringContainsString('href="' . $link . '"', $page);
        }
        $this->assertStringContainsString('href="/favicon.ico?v=' . $version . '" sizes="16x16 32x32 48x48"', $this->get('/no-such-page')->body, 'the not-found page too');
    }

    public function testThePicturesAreMadeOnceInTheirSizes(): void
    {
        if (!extension_loaded('imagick') || \Imagick::queryFormats('SVG') === []) {
            $this->markTestSkipped('Imagick with SVG is not here');
        }
        $ico = $this->get('/favicon.ico');
        $this->assertSame('image/x-icon', $ico->headers['Content-Type']);
        $frames = new \Imagick();
        $frames->setFormat('ico'); // an icon file has no magic Imagick knows by itself
        $frames->readImageBlob($ico->body);
        $sizes = [];
        foreach ($frames as $frame) {
            $sizes[] = $frame->getImageWidth();
        }
        sort($sizes);
        $this->assertSame([16, 32, 48], $sizes);
        foreach (['/apple-touch-icon.png' => 180, '/icon-192.png' => 192, '/icon-512.png' => 512, '/icon-maskable-512.png' => 512] as $path => $size) {
            $r = $this->get($path);
            $this->assertSame('image/png', $r->headers['Content-Type'], $path);
            $im = new \Imagick();
            $im->readImageBlob($r->body);
            $this->assertSame([$size, $size], [$im->getImageWidth(), $im->getImageHeight()], $path);
        }
        // iOS draws no transparency: the corner of the touch icon is the background, the plain icon's is clear
        $touch = new \Imagick();
        $touch->readImageBlob($this->get('/apple-touch-icon.png')->body);
        $this->assertSame(1.0, round($touch->getImagePixelColor(0, 0)->getColorValue(\Imagick::COLOR_ALPHA), 2));
        $plain = new \Imagick();
        $plain->readImageBlob($this->get('/icon-512.png')->body);
        $this->assertSame(0.0, round($plain->getImagePixelColor(0, 0)->getColorValue(\Imagick::COLOR_ALPHA), 2));
        $this->assertNotEmpty(glob($this->dir . '/var/icons/example/*/favicon.ico'), 'kept for the next request');
    }

    public function testTheLogoIsFoundAmongTheTemplatesAndServesThePagesToo(): void
    {
        $dir = $this->dir . '/site';
        mkdir($dir . '/templates', 0777, true);
        file_put_contents($dir . '/templates/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><path fill="#a3c" d="M0 0h8v8H0z"/></svg>');
        $site = fn (array $declaration = []) => new Site(1, 'own', 'ru', true, ['ru' => ['prefix' => '', 'machine' => false, 'position' => 0]], ['own.test' => 'primary'], $declaration, $dir);
        $this->assertSame('#aa33cc', Icons::declared($site())['background'], "the logo's first fill, without a word in site.json");
        $this->assertSame('#102030', Icons::declared($site(['icon' => ['background' => '#102030']]))['background']);
        $this->assertStringStartsWith('data:image/svg+xml,%3Csvg', (string) Icons::dataUri($site()));
        $this->assertNull(Icons::declared($site(['icon' => ['svg' => 'other.svg']])), 'another file named, and absent');
        $this->assertStringContainsString('"logo":', json_encode(['logo' => Icons::dataUri($site())]));
    }

    public function testASiteWithoutAnIconHasNone(): void
    {
        $site = new Site(1, 'bare', 'ru', true, ['ru' => ['prefix' => '', 'machine' => false, 'position' => 0]], ['bare.test' => 'primary'], [], '/nowhere');
        $this->assertNull(Icons::version($site));
        $this->assertNull((new Icons($this->dir . '/var'))->serve($site, '/favicon.ico'));
    }
}
