<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Kernel;
use Ramonak\Media\Svg;
use Ramonak\Operation\Actor;
use Ramonak\OperationError;
use Ramonak\Http\Request;

final class SvgTest extends TestCase
{
    private const ART = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 60"><defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="rgb(0,0,0)"/></linearGradient><path id="p" d="M0 0h120v60z"/></defs><use href="#p" style="fill:url(#g); stroke:#111"/><title>Vector</title></svg>';

    public function testStaticVectorAndIntrinsicDimensions(): void
    {
        self::assertSame([120, 60], Svg::validate(self::ART));
        self::assertSame([240, 120], Svg::validate(str_replace('viewBox=', 'width="240px" viewBox=', self::ART)));
        self::assertSame([null, null], Svg::validate('<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>'));
        self::assertSame([120, 60], Svg::validate("\xef\xbb\xbf" . '<?xml version="1.0" encoding="UTF-8"?>' . self::ART));
    }

    public function testUnsafeOrUnsupportedSvgIsRefused(): void
    {
        $root = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">';
        foreach ([
            '<script>alert(1)</script>', '<foreignObject><p xmlns="http://www.w3.org/1999/xhtml">x</p></foreignObject>',
            '<rect onload="alert(1)"/>', '<use href="https://example.test/a.svg#p"/>',
            '<use xlink:href="javascript:alert(1)"/>', '<use href="#absent"/>',
            '<image href="data:image/svg+xml;base64,abc"/>', '<animate attributeName="href" to="javascript:alert(1)"/>',
            '<style>@import "https://example.test/x.css";</style>', '<path fill="url(https://example.test/x)"/>',
            '<path style="fill:u\72 l(https://example.test/x)"/>', '<path style="background:red"/>',
            '<g xml:base="https://example.test/"><path/></g>', '<?xml-stylesheet href="remote.css"?>',
            '<g id="a"><use href="#a"/></g>',
        ] as $bad) {
            try {
                Svg::validate($root . $bad . '</svg>');
                self::fail('Unsafe SVG accepted: ' . $bad);
            } catch (OperationError $e) {
                self::assertSame('media_svg_unsafe', $e->error);
            }
        }
        foreach ([
            '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . self::ART,
            '<?xml version="1.0" encoding="ISO-8859-1"?>' . self::ART,
            '<svg><rect/></svg>', '<svg xmlns="http://www.w3.org/2000/svg"><g></svg>',
        ] as $bad) {
            try {
                Svg::validate($bad);
                self::fail('Invalid SVG accepted');
            } catch (OperationError $e) {
                self::assertSame('media_svg_unsafe', $e->error);
            }
        }
    }

    public function testLibraryKeepsVectorBytesAndRendersWithoutRasterCopies(): void
    {
        $dir = sys_get_temp_dir() . '/ramonak-svg-' . bin2hex(random_bytes(6));
        mkdir($dir . '/var', 0755, true);
        mkdir($dir . '/public', 0755);
        $old = umask(0077);
        try {
            $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $dir . '/db.sqlite'],
                'var_dir' => $dir . '/var', 'sites_dir' => dirname(__DIR__) . '/examples/sites',
                'cache_dir' => $dir . '/public/_cache', 'media_dir' => $dir . '/public/media', 'experimental' => false]));
            $k->migrate();
            $site = $k->sites->sync('example');
            $actor = new Actor('m-1', 'davierany', 'test');
            $op = fn ($name, $input) => $k->operations->run($site, $actor, $name, $input);
            $a = $op('media.add', ['data_base64' => base64_encode(self::ART), 'alt' => ['ru' => 'Vector']]);
            self::assertSame(['image/svg+xml', 120, 60], [$a['mime'], $a['width'], $a['height']]);
            self::assertSame(hash('sha256', self::ART), $a['sha256']);
            $f = $dir . '/public' . $a['path'];
            self::assertSame(self::ART, file_get_contents($f));
            self::assertSame(0644, fileperms($f) & 0777);
            self::assertSame(0755, fileperms(dirname($f)) & 0777);
            self::assertSame(0755, fileperms(dirname(dirname($f))) & 0777);
            self::assertSame($a['path'], $op('media.add', ['data_base64' => base64_encode(self::ART)])['path']);
            self::assertSame(1, (int) $k->db->value('SELECT COUNT(*) FROM media'));
            $out = $k->images->rewrite('<img src="' . $a['path'] . '">', $site->id, 'ru');
            self::assertStringContainsString('src="' . $a['path'] . '"', $out);
            self::assertStringContainsString('width="120" height="60"', $out);
            self::assertStringContainsString('alt="Vector"', $out);
            self::assertStringNotContainsString('srcset=', $out);
            self::assertStringNotContainsString('.avif', $out);
            $variant = str_replace(['/media/', '.svg'], ['/media/w160/', '.avif'], $a['path']);
            self::assertSame(404, $k->handle(new Request('GET', 'example.test', $variant, ''))->status);
            try {
                $op('media.add', ['data_base64' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')]);
                self::fail('Active SVG published');
            } catch (OperationError $e) {
                self::assertSame('media_svg_unsafe', $e->error);
            }
            self::assertSame(1, (int) $k->db->value('SELECT COUNT(*) FROM media'));
        } finally {
            umask($old);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
