<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Media\AvifCodec;

final class AvifCodecTest extends TestCase
{
    public function testPaletteImagesEncodeAsAvifWithTheirAlpha(): void
    {
        if (!AvifCodec::usable() || !function_exists('imagecreatefromavif')) {
            $this->markTestSkipped('GD with AVIF read and write support is needed');
        }
        foreach ([false, true] as $transparent) {
            $gd = imagecreate(64, 32);
            $color = imagecolorallocate($gd, 25, 70, 120);
            $clear = imagecolorallocate($gd, 240, 240, 240);
            imagefill($gd, 0, 0, $color);
            if ($transparent) {
                imagecolortransparent($gd, $clear);
                imagefilledrectangle($gd, 32, 0, 63, 31, $clear);
            }
            $this->assertFalse(imageistruecolor($gd));
            ob_start();
            imagepng($gd);
            $png = (string) ob_get_clean();
            [$bytes, $w, $h] = (new AvifCodec())->avif($png, 64, 64, 80);
            $this->assertNotSame('', $bytes);
            $this->assertSame([64, 32], [$w, $h]);
            $decoded = imagecreatefromstring($bytes);
            $this->assertInstanceOf(\GdImage::class, $decoded);
            $this->assertSame([64, 32], [imagesx($decoded), imagesy($decoded)]);
            $this->assertLessThan(8, imagecolorsforindex($decoded, imagecolorat($decoded, 8, 16))['alpha']);
            if ($transparent) {
                $this->assertGreaterThan(119, imagecolorsforindex($decoded, imagecolorat($decoded, 56, 16))['alpha']);
            }
        }
    }

    public function testFlatTruecolorPngAlsoEncodesAfterImagickPreparation(): void
    {
        if (!AvifCodec::usable() || !function_exists('imagecreatefromavif')) {
            $this->markTestSkipped('GD with AVIF read and write support is needed');
        }
        $gd = imagecreatetruecolor(400, 300);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 25, 70, 120));
        ob_start();
        imagepng($gd);
        $png = (string) ob_get_clean();
        [$bytes, $w, $h] = (new AvifCodec())->avif($png, 200, 200, 55);
        $this->assertSame([200, 150], [$w, $h]);
        $decoded = imagecreatefromstring($bytes);
        $this->assertInstanceOf(\GdImage::class, $decoded);
        $this->assertSame([200, 150], [imagesx($decoded), imagesy($decoded)]);
    }
}
