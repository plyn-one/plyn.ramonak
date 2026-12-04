<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Media\Layout;

/** The width a picture takes in a page of Prastora, from the frames its core declares and the columns of its blocks. */
final class LayoutTest extends TestCase
{
    /** Prastora's variant a: portrait 22 units and 4 columns, landscape 80 and 12, wide 85 and 12 on 85 % of the window. */
    private const FRAMES = '[{"name":"portrait","from":0,"to":50,"units":22,"cols":4,"grow":"pure"},{"name":"landscape","from":50,"to":125,"units":80,"cols":12,"grow":"pure"},{"name":"wide","from":125,"to":null,"units":85,"cols":12,"grow":{"share":0.85}}]';

    public function testABlockOfColumnsIsItsShareOfTheCanvasInEachFrame(): void
    {
        $layout = Layout::fromFrames(json_decode(self::FRAMES, true));
        // five of twelve columns on landscape and wide, three of four on portrait; gutters 1 and 2rem, gaps 1.5rem
        self::assertSame('(min-width: 125rem) 32.88vw, (min-width: 50rem) 38.49vw, 66.48vw', $layout->sizes([['x' => '8-12', 'xp' => '2-4', 'xw' => null]]));
        // a canvas in half of a canvas: half of that half; on portrait both take the whole width
        $nested = $layout->sizes([['x' => '1-6', 'xp' => null, 'xw' => null], ['x' => '1-6', 'xp' => null, 'xw' => null]]);
        self::assertStringContainsString('(min-width: 50rem) 22.34vw, 90.91vw', $nested);
        self::assertSame('(min-width: 125rem) 81vw, (min-width: 50rem) 95vw, 90.91vw', $layout->sizes([]), 'outside the columns, the canvas within its gutters');
        $capped = Layout::fromFrames([['name' => 'portrait', 'from' => 0, 'units' => 20, 'cols' => 4, 'grow' => 'pure'],
            ['name' => 'landscape', 'from' => 50, 'units' => 60, 'cols' => 12, 'grow' => ['cap' => 90]]]);
        self::assertSame('(min-width: 50rem) min(93.33vw, 84rem), 90vw', $capped->sizes([]), 'a canvas that stops growing stops its pictures too');
    }

    public function testTheCoreSaysItsFramesInItsFirstComment(): void
    {
        $file = sys_get_temp_dir() . '/ramonak-layout-' . bin2hex(random_bytes(4)) . '.min.css';
        file_put_contents($file, "/*! prastora core\n   frames (rem of the window): " . str_replace(['"grow":"pure"}', '"grow":{"share":0.85}}'], ['"grow":"pure","gutter":0,"gap":0}', '"grow":{"share":0.85},"gutter":0,"gap":0}'], self::FRAMES) . " */\n@layer a;");
        try {
            self::assertSame('(min-width: 125rem) 85vw, (min-width: 50rem) 100vw, 100vw', Layout::ofCore($file)->sizes([]), 'the gutter and gap the core declares');
        } finally {
            unlink($file);
        }
        self::assertNull(Layout::ofCore(sys_get_temp_dir() . '/no-such-core.min.css'));
    }

    public function testEachPictureKnowsTheBlocksItIsIn(): void
    {
        $blocks = Layout::blocks('<div data-l="canvas"><figure data-x="8-12" data-xp="2-4"><div data-l="canvas"><p data-x="1-6"><img src="/a.avif" alt=""></p></div></figure>'
            . '<div><img src="/a.avif" alt=""></div></div><p><img src="/b.avif" alt=""></p>');
        self::assertSame([[['x' => '8-12', 'xp' => '2-4', 'xw' => null], ['x' => '1-6', 'xp' => null, 'xw' => null]], [['x' => null, 'xp' => null, 'xw' => null]]], $blocks['/a.avif']);
        self::assertSame([null], $blocks['/b.avif']);
    }
}
