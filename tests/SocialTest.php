<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Media\Social;
use Ramonak\Site;

/** The picture shown with a link: which one a page gives, and a JPEG of one whose format social networks do not read. */
final class SocialTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-social-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/public/assets', 0777, true);
        // the header of a PNG is enough to be measured
        foreach (['site' => [850, 446], 'wide' => [1280, 720], 'portrait' => [720, 1000], 'small' => [320, 180]] as $name => [$w, $h]) {
            $ihdr = 'IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
            file_put_contents($this->dir . "/public/assets/{$name}.png", "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)));
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function of(array $fields, array $declaration = ['social_image' => '/assets/site.png']): ?array
    {
        $site = new Site(1, 'a', 'ru', true, ['ru' => ['prefix' => '', 'machine' => false, 'position' => 0]], ['a.test' => 'primary'], $declaration, $this->dir);
        return (new Social($this->dir . '/public', $this->dir . '/var'))->of($site, $fields);
    }

    public function testAPageGivesItsOwnPictureWhenItSuitsAndTheSitesOtherwise(): void
    {
        $site = ['url' => 'https://a.test/assets/site.png', 'width' => 850, 'height' => 446];
        $this->assertSame($site, $this->of([]), 'never enlarged');
        $this->assertSame($site, $this->of(['image' => '/assets/portrait.png']), 'a portrait would be cut');
        $this->assertSame($site, $this->of(['image' => '/assets/small.png']));
        $this->assertSame('https://a.test/assets/wide.png', $this->of(['image' => '/assets/wide.png'])['url']);
        $this->assertSame('https://a.test/assets/portrait.png', $this->of(['social_image' => 'assets/portrait.png', 'image' => '/assets/wide.png'])['url'], 'the one chosen for it');
        $this->assertSame('https://a.test/assets/portrait.png', $this->of(['image' => '/assets/portrait.png'], [])['url'], 'better than none');
        $this->assertSame('https://a.test/assets/wide.png', $this->of([], ['image' => '/assets/wide.png'])['url']);
        $this->assertNull($this->of([], []));
    }

    public function testAWebpIsGivenAsAJpeg(): void
    {
        if (!extension_loaded('imagick') || \Imagick::queryFormats('WEBP') === []) {
            $this->markTestSkipped('needs Imagick with WebP');
        }
        $im = new \Imagick();
        $im->newImage(1600, 800, new \ImagickPixel('#336699'), 'webp');
        file_put_contents($this->dir . '/public/assets/photo.webp', $im->getImagesBlob());
        $this->assertSame(['url' => 'https://a.test/social-image/assets/photo.webp.jpg', 'width' => 1200, 'height' => 600], $this->of(['image' => '/assets/photo.webp']));
        $social = new Social($this->dir . '/public', $this->dir . '/var');
        $size = getimagesizefromstring($social->serve('/social-image/assets/photo.webp.jpg')->body);
        $this->assertSame([1200, 600, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        foreach (['/social-image/assets/none.webp.jpg', '/social-image/assets/../secret.webp.jpg', '/social-image/var/a.webp.jpg', '/social-image/assets/site.png.jpg'] as $path) {
            $this->assertNull($social->serve($path), $path);
        }
    }
}
