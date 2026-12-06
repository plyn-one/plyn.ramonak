<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Csp;
use Ramonak\Htaccess;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\Site;

/** The Content-Security-Policy of the sites: one header for a site, and in enforce the meta of a page's own styles. */
final class CspTest extends TestCase
{
    private const TEMPLATES = __DIR__ . '/../templates';

    private static function site(array $csp = [], string $key = 'a'): Site
    {
        return new Site(1, $key, 'ru', true, ['ru' => ['prefix' => '', 'machine' => false, 'position' => 0]],
            ['a.example' => 'primary', 'www.a.example' => 'alias'], $csp === [] ? [] : ['csp' => $csp], '/nowhere');
    }

    public function testOffSendsNothingAndChangesNoPage(): void
    {
        $csp = new Csp(null, self::TEMPLATES);
        $this->assertNull($csp->header(self::site()));
        $html = '<html><head><meta charset="utf-8"><style>a{}</style></head><body></body></html>';
        $this->assertSame($html, $csp->meta(self::site(), $html));
        $this->assertSame('off', $csp->signature(self::site()));
    }

    public function testTheHeaderClosesScriptsToAllButTheSiteAndTheEnginesOwn(): void
    {
        $site = self::site();
        [$name, $policy] = (new Csp('enforce', self::TEMPLATES))->header($site);
        $this->assertSame('Content-Security-Policy', $name);
        preg_match('~<script>(.*?)</script>~s', (string) file_get_contents(self::TEMPLATES . '/head.twig'), $theme);
        $hash = "'sha256-" . base64_encode(hash('sha256', $theme[1], true)) . "'";
        $this->assertSame("default-src 'self'; script-src 'self' {$hash} 'unsafe-inline'; style-src 'self' 'unsafe-inline'; style-src-attr 'none'; "
            . "img-src 'self' data:; frame-src 'none'; worker-src 'none'; form-action 'self'; object-src 'none'; base-uri 'self'; "
            . "frame-ancestors 'self'; require-trusted-types-for 'script'; trusted-types 'none'", $policy);
        $this->assertSame('Content-Security-Policy-Report-Only', (new Csp('report-only', self::TEMPLATES))->header($site)[0]);
        $this->assertSame('enforce', (new Csp(['a' => 'enforce', '*' => 'off'], self::TEMPLATES))->mode($site));
        $this->assertSame('off', (new Csp(['a' => 'enforce', '*' => 'off'], self::TEMPLATES))->mode(self::site(key: 'b')));
    }

    public function testTrustedTypesAreOnUnlessTheInstallationSaysOff(): void
    {
        $tt = "require-trusted-types-for 'script'; trusted-types 'none'";
        $this->assertStringEndsWith($tt, (new Csp('enforce', self::TEMPLATES))->policy(self::site()));
        $this->assertStringNotContainsString('trusted-types', (new Csp('enforce', self::TEMPLATES, false))->policy(self::site()));
        $this->assertStringNotContainsString('trusted-types', (new Csp('enforce', self::TEMPLATES, ['a' => false]))->policy(self::site()));
        $this->assertStringEndsWith($tt, (new Csp('enforce', self::TEMPLATES, ['a' => false]))->policy(self::site(key: 'b')), "'*' is on when not said");
        $this->assertStringEndsWith("trusted-types widget 'allow-duplicates'", (new Csp('enforce', self::TEMPLATES))->policy(self::site(['trusted-types' => ['widget', "'allow-duplicates'"]])));
        $this->expectException(\InvalidArgumentException::class);
        (new Csp('enforce', self::TEMPLATES))->policy(self::site(['trusted-types' => ['a b; script-src *']]));
    }

    public function testASiteAddsWhatItUses(): void
    {
        $policy = (new Csp('enforce', self::TEMPLATES))->policy(self::site(['connect-src' => ['https://tiles.example.org'], 'worker-src' => ['blob:'],
            'img-src' => ['blob:'], 'frame-src' => ['https://www.youtube-nocookie.com']]));
        $this->assertStringContainsString("connect-src 'self' https://tiles.example.org;", $policy);
        $this->assertStringContainsString("worker-src blob:;", $policy);
        $this->assertStringContainsString("img-src 'self' data: blob:;", $policy);
        $this->assertStringContainsString("frame-src https://www.youtube-nocookie.com;", $policy);
    }

    public function testASiteCannotOpenScriptsOrWriteAnotherDirective(): void
    {
        foreach ([['script-src' => ["'unsafe-inline'"]], ['script-src' => ['https://*.cdn.example']], ['script-src' => ['data:']],
            ['script-src' => ["'unsafe-eval'"]], ['style-src' => ['https://a.example; script-src *']], ['default-src' => ['*']],
            ['img-src' => ['"x"']], ['connect-src' => 'https://a.example']] as $declared) {
            try {
                (new Csp('enforce', self::TEMPLATES))->policy(self::site($declared));
                $this->fail('accepted ' . json_encode($declared));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new Csp('on', self::TEMPLATES);
    }

    public function testTheMetaAllowsTheStylesOfTheHeadOnly(): void
    {
        $csp = new Csp('enforce', self::TEMPLATES);
        $html = "<!doctype html>\n<html><head>\n<meta charset=\"utf-8\">\n<style data-prastora-core>a{color:red}\r\nb{}</style>"
            . "<style data-ramonak-site>.x{}</style></head><body><style>.evil{}</style></body></html>";
        $out = $csp->meta(self::site(['style-src' => ['https://fonts.example.org']]), $html);
        $core = "'sha256-" . base64_encode(hash('sha256', "a{color:red}\nb{}", true)) . "'"; // line ends as the parser gives them
        $site = "'sha256-" . base64_encode(hash('sha256', '.x{}', true)) . "'";
        $meta = "<meta http-equiv=\"Content-Security-Policy\" content=\"style-src-elem 'self' https://fonts.example.org {$core} {$site}\">";
        $this->assertStringContainsString("<meta charset=\"utf-8\">\n{$meta}\n<style data-prastora-core>", $out, 'right after the charset, before any style');
        $this->assertStringNotContainsString(Csp::hash('.evil{}'), $out, 'a style of the body gains no trust');
        $this->assertSame($html, (new Csp('report-only', self::TEMPLATES))->meta(self::site(), $html), 'a meta cannot report: none before enforce');
        // without a charset first, at the start of the head
        $this->assertStringStartsWith('<html><head>' . "\n" . '<meta http-equiv', $csp->meta(self::site(), '<html><head><style>a{}</style><meta charset="utf-8"></head></html>'));
    }

    public function testTheWebServerGivesEachSiteItsPolicyAndNoneToAnotherApplication(): void
    {
        $csp = new Csp('enforce', self::TEMPLATES);
        $header = $csp->header(self::site());
        $ht = Htaccess::render(false, '_cache', ['stats.a.example' => 'stats'], null, ['a.example' => $header, 'www.a.example' => $header]);
        $this->assertStringContainsString("  SetEnvIfNoCase Host ^a\\.example(:[0-9]+)?\$ RAMONAK_CSP_1\n  SetEnvIfNoCase Host ^www\\.a\\.example(:[0-9]+)?\$ RAMONAK_CSP_1\n", $ht);
        $this->assertSame(1, substr_count($ht, 'Header always set Content-Security-Policy "'), 'one line for one policy');
        $this->assertStringContainsString('Header always set Content-Security-Policy "' . $header[1] . '" env=RAMONAK_CSP_1', $ht);
        $this->assertStringNotContainsString('stats', substr($ht, (int) strpos($ht, '# the Content-Security-Policy')));
        $this->assertSame(Htaccess::render(false), Htaccess::render(false, '_cache', [], null, []), 'off writes the .htaccess it was');
        foreach ([['stats.a.example' => $header], ['a.example' => ['Content-Security-Policy', 'a "b"']], ['a.example' => ['X-Other', 'a']]] as $bad) {
            try {
                Htaccess::render(false, '_cache', ['stats.a.example' => 'stats'], null, $bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testEveryPageAndAnswerOfTheSiteCarriesItAndBuiltPagesFollowTheMode(): void
    {
        $dir = sys_get_temp_dir() . '/ramonak-csp-' . bin2hex(random_bytes(4));
        mkdir($dir . '/var', 0777, true);
        $kernel = fn (string $mode): Kernel => new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $dir . '/db.sqlite'], 'var_dir' => $dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $dir . '/public/_cache', 'experimental' => false, 'csp' => $mode]));
        try {
            $k = $kernel('enforce');
            $k->migrate();
            $site = $k->sites->sync('example');
            $k->templates->check();
            $k->operations->run($site, new Actor('m-1', 'davierany', 'claude'), 'content.create', ['item' => 'home', 'kind' => 'home', 'lang' => 'ru', 'path' => '/']);
            $k->operations->run($site, new Actor('m-1', 'davierany', 'claude'), 'content.save', ['item' => 'home', 'lang' => 'ru', 'publish' => true,
                'fields' => ['title' => 'Бюро', 'body' => '<p>Текст</p><style data-ramonak-subset>.evil{}</style>']]);
            $page = $k->handle(new Request('GET', 'example.test', '/', ''));
            $this->assertSame($k->csp->policy($site), $page->headers['Content-Security-Policy']);
            $this->assertMatchesRegularExpression('~<meta charset="utf-8">\n<meta http-equiv="Content-Security-Policy" content="style-src-elem \'self\'">~', $page->body);
            $this->assertStringContainsString('<style data-ramonak-subset>.evil{}</style>', $page->body, 'a marker in the content is left as it is');
            $this->assertStringContainsString('<meta http-equiv="Content-Security-Policy"', $k->handle(new Request('GET', 'example.test', '/nothing-here', ''))->body, 'the not-found page too');
            $this->assertArrayHasKey('Content-Security-Policy', $k->handle(new Request('GET', 'example.test', '/robots.txt', ''))->headers);
            $this->assertFileExists($dir . '/public/_cache/example.test/index.html');
            // another mode: the built pages are out of date, as when a template changes
            $this->assertSame([], $k->templates->check());
            $this->assertSame(['example' => 1], $kernel('report-only')->templates->check());
            $this->assertFileDoesNotExist($dir . '/public/_cache/example.test/index.html');
            $this->assertSame(['example' => 0], $kernel('off')->templates->check(), 'off is a change too');
            $this->assertArrayNotHasKey('Content-Security-Policy', $kernel('off')->handle(new Request('GET', 'example.test', '/', ''))->headers);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
