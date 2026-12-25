<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;

/** One language written in two scripts: be, and be-Latn at the path be-latn. */
final class LanguageTagTest extends TestCase
{
    private string $dir;
    private Kernel $k;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-tag-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/sites/scripts/templates', 0777, true);
        file_put_contents($this->dir . '/sites/scripts/templates/home.twig',
            "<html lang=\"{{ site.lang }}\"><head>{% include '@ramonak/head.twig' %}</head><body><nav>{% for l in languages %}<a href=\"{{ l.path }}\">{{ l.lang }}</a>{% endfor %}</nav><main><h1>{{ page.fields.title }}</h1></main></body></html>");
        file_put_contents($this->dir . '/sites/scripts/templates/404.twig', '{% for l in languages %}<a href="{{ l.path }}">{{ l.lang }}</a>{% endfor %}');
        file_put_contents($this->dir . '/sites/scripts/site.json', json_encode(['key' => 'scripts', 'name' => 'Scripts', 'default_language' => 'en',
            'indexable' => true, 'domains' => ['scripts.test' => 'primary'],
            'languages' => [['lang' => 'en', 'prefix' => 'en', 'machine' => false, 'locale' => 'en_GB'], ['lang' => 'be', 'prefix' => 'be', 'machine' => false],
                ['lang' => 'be-Latn', 'prefix' => 'be-latn', 'machine' => false, 'locale' => 'be_BY']],
            'kinds' => ['home' => ['template' => 'home.twig', 'fields' => ['title' => ['type' => 'text', 'required' => true]]]]]));
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => $this->dir . '/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false]));
        $this->k->migrate();
        $site = $this->k->sites->sync('scripts');
        $this->k->operations->run($site, new Actor('m-1', 'trusted', 'test'), 'content.import', ['items' => [
            ['item' => 'home', 'kind' => 'home', 'lang' => 'en', 'path' => '/en', 'fields' => ['title' => 'Wave'], 'publish' => true],
            ['item' => 'home', 'kind' => 'home', 'lang' => 'be', 'path' => '/be', 'fields' => ['title' => 'Хваля'], 'publish' => true],
            ['item' => 'home', 'kind' => 'home', 'lang' => 'be-Latn', 'path' => '/be-latn', 'fields' => ['title' => 'Chvala'], 'publish' => true],
        ]]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[TestDox('a language with a script is chosen by its whole tag')]
    public function testChosenByItsWholeTag(): void
    {
        foreach (['be-Latn' => '/be-latn', 'be-latn-BY;q=0.9,be;q=0.8' => '/be-latn', 'be' => '/be', 'be-BY,be-Latn;q=0.5' => '/be', 'be-tarask' => '/be',
            'be-Latn;q=0,en' => '/en', 'sr-Latn,be-Latn;q=0.4' => '/be-latn', 'en-GB' => '/en', 'de' => '/en', '' => '/en'] as $accept => $to) {
            $r = $this->k->handle(new Request('GET', 'scripts.test', '/', '', ['accept-language' => $accept]));
            $this->assertSame([302, 'https://scripts.test' . $to], [$r->status, $r->headers['Location']], "Accept-Language: {$accept}");
        }
    }

    public function testALanguageWithNoPublishedHomeIsNotOffered(): void
    {
        $run = fn (string $operation, array $input) => $this->k->operations->run($this->k->sites->byKey('scripts'), new Actor('m-1', 'trusted', 'test'), $operation, $input);
        $root = fn (string $accept) => $this->k->handle(new Request('GET', 'scripts.test', '/', '', ['accept-language' => $accept]))->headers['Location'];
        $offered = function (string $path): array {
            preg_match_all('~<a href="([^"]+)"~', $this->k->handle(new Request('GET', 'scripts.test', $path, ''))->body, $m);
            return $m[1];
        };
        $this->assertSame(['/en', '/be', '/be-latn'], $offered('/en'));
        $this->assertFileExists($this->dir . '/public/_cache/scripts.test/en/index.html');

        $run('publication.unpublish', ['item' => 'home', 'lang' => 'be-Latn']);
        $this->assertSame('https://scripts.test/be', $root('be-Latn'), 'the next of the tag that has a home');
        $this->assertSame(['/en', '/be'], $offered('/en'), 'the built page is made anew');

        $run('publication.unpublish', ['item' => 'home', 'lang' => 'en']);
        $this->assertSame('https://scripts.test/be', $root('de'), 'not the default language while it has no home');
        $this->assertSame(['/en', '/be'], $offered('/en'), 'a page not found names its own language and those that have a home');

        // a page of its own is offered in a language that has no home yet
        $run('content.import', ['items' => [
            ['item' => 'inner', 'kind' => 'home', 'lang' => 'be', 'path' => '/be/inner', 'fields' => ['title' => 'Унутры'], 'publish' => true],
            ['item' => 'inner', 'kind' => 'home', 'lang' => 'be-Latn', 'path' => '/be-latn/inner', 'fields' => ['title' => 'Unutry'], 'publish' => true]]]);
        $this->assertSame(['/be/inner', '/be-latn/inner'], $offered('/be/inner'));

        $run('publication.publish', ['item' => 'home', 'lang' => 'be-Latn']);
        $this->assertSame('https://scripts.test/be-latn', $root('be-Latn'));
        $this->assertSame(['/be', '/be-latn'], $offered('/be'));
    }

    public function testItsPageCarriesTheTagTheAddressAndTheLocale(): void
    {
        $page = $this->k->handle(new Request('GET', 'scripts.test', '/be-latn', ''))->body;
        $this->assertStringContainsString('<html lang="be-Latn"', $page);
        $this->assertStringContainsString('hreflang="be-Latn" href="https://scripts.test/be-latn"', $page);
        $this->assertStringContainsString('hreflang="be" href="https://scripts.test/be"', $page);
        $this->assertStringContainsString('og:locale" content="be_BY"', $page);
        $this->assertStringContainsString('og:locale" content="be"', $this->k->handle(new Request('GET', 'scripts.test', '/be', ''))->body, 'without a locale, the tag');
        $this->assertStringContainsString('hreflang="be-Latn" href="https://scripts.test/be-latn"', $this->k->handle(new Request('GET', 'scripts.test', '/sitemap.xml', ''))->body);
    }
}
