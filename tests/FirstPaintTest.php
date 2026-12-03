<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Render\FirstPaint;

/** A page's Prastora core: the rules the page can use inline in its place, the whole core linked for print and let in by full.js. */
final class FirstPaintTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-firstpaint-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/assets/prastora/abc', 0777, true);
        // an index as Prastora's subset.mjs writes it: the first comment, the wrappers and the items with what they need
        file_put_contents($this->dir . '/assets/prastora/abc/core.rules.json', json_encode(['format' => 1,
            'head' => '/*! prastora core frames: [] */',
            'wrappers' => [[], ['@layer base'], ['@layer base', '@media (width <= 50em)']],
            'items' => [
                [0, '@layer reset,base;', null],
                [1, ':where(p){margin:0}', [['t:p']]],
                [1, ':where(table){border:0}', [['t:table']]],
                [2, ':where([data-x="1-7"]){grid-column:1}', [['a:data-x=1-7']]],
                [2, ':where(.mh-x),:where(#y){color:red}', [['c:mh-x'], ['i:y']]],
                [1, ':where(nav) :where(a){color:blue}', [['t:a', 't:nav']]],
            ]]));
        file_put_contents($this->dir . '/assets/prastora/abc/core.min.css', '/* the whole core */');
        file_put_contents($this->dir . '/assets/prastora/abc/full.js', '');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testThePageHoldsOnlyTheRulesItCanUse(): void
    {
        $page = '<!doctype html><html><head><link rel="stylesheet" href="/assets/prastora/abc/core.min.css" data-prastora-inline><style>.site{}</style></head>'
            . '<body><p data-x="1-7">One</p><a id="y" href="/">Two</a></body></html>';
        $html = (new FirstPaint($this->dir))->rewrite($page);
        self::assertStringContainsString('<style data-prastora-core>/*! prastora core frames: [] */@layer reset,base;@layer base{:where(p){margin:0}@media (width <= 50em){:where([data-x="1-7"]){grid-column:1}:where(.mh-x),:where(#y){color:red}}}' . "\n" . '</style>', $html);
        self::assertStringNotContainsString('table', $html, 'a rule for what the page lacks stays out');
        self::assertStringNotContainsString('color:blue', $html, 'a link outside a nav does not bring the rule of links in a nav');
        self::assertStringContainsString('<link rel="stylesheet" href="/assets/prastora/abc/core.min.css" media="print" data-prastora-full><style>.site{}</style>', $html, 'the whole core keeps its place, before the site\'s own styles');
        self::assertStringContainsString('<script src="/assets/prastora/abc/full.js" defer></script></body>', $html);
        self::assertStringNotContainsString('data-prastora-inline', $html);
    }

    public function testWithoutAnIndexOrAMarkTheLinkStays(): void
    {
        $unmarked = '<html><head><link rel="stylesheet" href="/assets/prastora/abc/core.min.css"></head><body><p>x</p></body></html>';
        self::assertSame($unmarked, (new FirstPaint($this->dir))->rewrite($unmarked));
        $elsewhere = '<html><head><link rel="stylesheet" href="/assets/other/core.min.css" data-prastora-inline></head><body></body></html>';
        self::assertSame($elsewhere, (new FirstPaint($this->dir))->rewrite($elsewhere));
        $outside = '<html><head><link rel="stylesheet" href="/../etc/core.min.css" data-prastora-inline></head><body></body></html>';
        self::assertSame($outside, (new FirstPaint($this->dir))->rewrite($outside));
        unlink($this->dir . '/assets/prastora/abc/full.js');
        $noLoader = '<html><head><link rel="stylesheet" href="/assets/prastora/abc/core.min.css" data-prastora-inline></head><body><p>x</p></body></html>';
        self::assertSame($noLoader, (new FirstPaint($this->dir))->rewrite($noLoader), 'without full.js the whole core would never reach the screen');
    }
}
