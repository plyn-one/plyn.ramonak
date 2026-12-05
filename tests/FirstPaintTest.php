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

    public function testTheSiteStylesKeepOnlyWhatThePageUsesAndLinkTheirWhole(): void
    {
        $site = '@property --x{syntax:"<color>";inherits:true;initial-value:red}@layer page{.used{color:red}.unused{color:blue}'
            . '@media (width <= 50em){.used .inner{margin:0}.used:hover{color:green}}}@keyframes k{to{opacity:0}}';
        $page = '<!doctype html><html><head><link rel="stylesheet" href="/assets/prastora/abc/core.min.css" data-prastora-inline>'
            . '<style data-ramonak-subset>' . $site . '</style></head><body><p class="used">One</p></body></html>';
        $html = (new FirstPaint($this->dir))->rewrite($page);
        $href = '/_ramonak/css/' . substr(hash('sha256', $site), 0, 20) . '.css';
        self::assertStringContainsString('<style data-ramonak-site>@property --x{syntax:"<color>";inherits:true;initial-value:red}'
            . '@layer page{.used{color:red}@media (width <= 50em){.used:hover{color:green}}}@keyframes k{to{opacity:0}}' . "\n"
            . '</style><link rel="stylesheet" href="' . $href . '" media="print" data-prastora-full>', $html);
        self::assertStringNotContainsString('.unused', $html);
        self::assertStringNotContainsString('.inner', $html, 'a rule for what a script may add later comes with the whole');
        self::assertSame($site, file_get_contents($this->dir . $href), 'the whole, written once by its hash');
        self::assertSame($html, (new FirstPaint($this->dir))->rewrite($page), 'the same page again is the same');
        $plain = '<html><head><style data-ramonak-subset>.a{color:red}</style></head><body></body></html>';
        self::assertSame($plain, (new FirstPaint($this->dir))->rewrite($plain), 'without the core inline there is no full.js to let the whole in');
    }

    public function testWhatTheContentOfAPageHoldsChoosesNothing(): void
    {
        // the head is the template's; a marker in the body (a page's content) is neither made inline nor written
        $evil = '<link rel="stylesheet" href="/assets/prastora/abc/core.min.css" data-prastora-inline><style data-ramonak-subset>.evil{color:red}</style>';
        $page = '<!doctype html><html><head><title>x</title></head><body><p>One</p>' . $evil . '</body></html>';
        self::assertSame($page, (new FirstPaint($this->dir))->rewrite($page));
        self::assertNull((new FirstPaint($this->dir))->layout($page));
        $both = '<!doctype html><html><head><link rel="stylesheet" href="/assets/prastora/abc/core.min.css" data-prastora-inline></head><body><p>One</p>'
            . '<style data-ramonak-subset>.evil{color:red}</style></body></html>';
        $html = (new FirstPaint($this->dir))->rewrite($both);
        self::assertStringContainsString('<style data-prastora-core>', $html);
        self::assertStringContainsString('<style data-ramonak-subset>.evil{color:red}</style>', $html, 'the body\'s marker stays as it is');
        self::assertDirectoryDoesNotExist($this->dir . '/_ramonak/css');
    }

    public function testTheIndexOfASiteStylesheetIsPrastoras(): void
    {
        $cases = [
            ':where(nav) :where(a)' => [['t:a', 't:nav']],
            '.mh-x, #y' => [['c:mh-x'], ['i:y']],
            '[data-x="1-7"]' => [['a:data-x=1-7']],
            ':root[data-theme=dark] .s' => [['c:s']],
            'a:hover, a:focus-visible' => [['t:a']],
            ':root' => null,
            '.a:not(.b) > .c' => [['c:a', 'c:c']],
            ':is(.a, .b) .c' => [['c:a', 'c:c'], ['c:b', 'c:c']],
            '.mh-header:has(#menu:focus-visible) .mh-button' => [['c:mh-button', 'c:mh-header']],
            '.назва' => [['c:назва']],
            'details[open] > summary' => [['t:details', 't:summary']],
            '.mh-languages a[aria-current=page]' => [['a:aria-current=page', 'c:mh-languages', 't:a']],
        ];
        foreach ($cases as $selector => $needs) {
            self::assertSame($needs, \Ramonak\Render\CssIndex::needsOf($selector), $selector);
        }
        $index = \Ramonak\Render\CssIndex::index('/*! head */@layer a,b;@layer a{.x{color:red}@media print{.y{color:blue}}}');
        self::assertSame(['format' => 1, 'head' => '/*! head */', 'wrappers' => [[], ['@layer a'], ['@layer a', '@media print']],
            'items' => [[0, '@layer a,b;', null], [1, '.x{color:red}', [['c:x']]], [2, '.y{color:blue}', [['c:y']]]]], $index);
    }

    public function testThePictureShownFirstIsAskedForFromTheHead(): void
    {
        $page = '<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>.a{}</style></head><body>'
            . '<img src="/a.avif" alt="" loading="lazy"><img src="/b.avif" srcset="/b-1.avif 100w, /b-2.avif 200w" sizes="(width > 50em) 30vw, 40vw" fetchpriority="high" alt=""></body></html>';
        $html = \Ramonak\Render\Renderer::preloadFirstPicture($page);
        self::assertStringContainsString('<meta name="viewport" content="width=device-width">' . "\n"
            . '<link rel="preload" as="image" href="/b.avif" type="image/avif" imagesrcset="/b-1.avif 100w, /b-2.avif 200w" imagesizes="(width > 50em) 30vw, 40vw" fetchpriority="high"><style>', $html);
        self::assertSame($html, \Ramonak\Render\Renderer::preloadFirstPicture($html), 'a page that preloads an image is left as it is');
        $none = str_replace(' fetchpriority="high"', '', $page);
        self::assertSame($none, \Ramonak\Render\Renderer::preloadFirstPicture($none));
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
