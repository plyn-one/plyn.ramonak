<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Bridge\Bridge;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Http\Response;
use Ramonak\Jobs\Translator;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\OperationError;
use Ramonak\Site;

/** The first slice end to end on SQLite, with the example site of examples/sites/example. */
final class KernelTest extends TestCase
{
    private string $dir;
    private Kernel $k;
    private Site $site;
    private Actor $agent;
    /** @var list<array{string,string}> */
    private array $translated = [];
    private array $glossaries = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        $this->k = $this->kernel(experimental: false);
        $this->k->migrate();
        $this->site = $this->k->sites->sync('example');
        $this->agent = new Actor('m-1', 'trusted', 'claude');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function kernel(bool $experimental): Kernel
    {
        $test = $this;
        $translator = new class($test) implements Translator {
            public function __construct(private KernelTest $test) {}
            public function translate(array $fields, array $types, string $from, string $to, array $glossary = []): array
            {
                $this->test->noteTranslation($from, $to, $glossary);
                return array_map(fn ($v) => "[{$to}] " . $v, $fields);
            }
        };
        return new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => $experimental,
            'template_auto_reload' => true, 'bridge' => ['example' => str_repeat('k', 40)]]), $translator);
    }

    public function noteTranslation(string $from, string $to, array $glossary = []): void
    {
        $this->translated[] = [$from, $to];
        $this->glossaries["{$from}>{$to}"] = array_column($glossary, 'target', 'source');
    }

    private function op(string $name, array $input, ?Actor $actor = null): array
    {
        return $this->k->operations->run($this->site, $actor ?? $this->agent, $name, $input);
    }

    private function get(string $path, string $host = 'example.test', string $method = 'GET', string $query = ''): Response
    {
        return $this->k->handle(new Request($method, $host, $path, $query));
    }

    private function page(string $key, string $kind, string $path, array $fields, bool $publish = true): array
    {
        $this->op('content.create', ['item' => $key, 'kind' => $kind, 'lang' => 'ru', 'path' => $path]);
        return $this->op('content.save', ['item' => $key, 'lang' => 'ru', 'fields' => $fields, 'publish' => $publish]);
    }

    /** The home of the site published in these languages, which its pages then offer. */
    private function homes(string ...$langs): void
    {
        $this->op('content.import', ['items' => array_map(fn (string $lang): array => ['item' => 'home', 'kind' => 'home', 'lang' => $lang,
            'path' => $lang === 'ru' ? '/' : '/' . $lang, 'origin' => $lang === 'ru' ? 'source' : 'edited', 'fields' => ['title' => $lang], 'publish' => true], $langs)]);
    }

    public function testACertificateFileThatIsNotThereIsNamedBeforeAnyConnection(): void
    {
        $this->expectExceptionMessage('no file of certificate authorities at ' . $this->dir . '/none.crt');
        new \Ramonak\Db('mysql:host=127.0.0.1;port=1', 'u', 'p', $this->dir . '/none.crt');
    }

    public function testATextChangedInSubstanceIsDatedByTheEngineAndATypoIsNot(): void
    {
        $body = '<p>' . implode(' ', array_map(fn ($i) => 'слово' . $i, range(1, 60))) . '</p>';
        $first = $this->page('n', 'news', '/news/n', ['title' => 'Новость', 'date' => '2026-11-01', 'body' => $body]);
        $this->assertSame('first', $first['updated'], 'a first publication is dated by its date');
        $save = fn (array $fields, array $more = []) => $this->op('content.save', ['item' => 'n', 'lang' => 'ru', 'fields' => $fields, 'publish' => true] + $more);
        $read = fn () => $this->op('content.read', ['item' => 'n'])['languages']['ru']['latest']['fields'];
        $typo = str_replace(['слово7 ', 'слово8 '], ['слова7 ', 'слова8 '], $body);
        $this->assertSame('unchanged', $save(['title' => 'Новость', 'date' => '2026-11-01', 'body' => $typo])['updated']);
        $this->assertArrayNotHasKey('updated', $read(), 'two typos date nothing');
        $this->assertSame('unchanged', $save(['title' => 'Новость', 'date' => '2026-11-01', 'body' => '<div class="x">' . $typo . '</div>'])['updated'], 'markup alone is no news');
        $more = str_replace('</p>', ' и ещё четыре новых слова</p>', $typo);
        $this->assertSame('set', $save(['title' => 'Новость', 'date' => '2026-11-01', 'body' => $more])['updated']);
        $today = $read()['updated'];
        $this->assertSame(date('Y-m-d'), $today);
        $this->assertSame('given', $save(['title' => 'Новость', 'date' => '2026-11-01', 'updated' => '2026-11-20', 'body' => $more . '<p>совсем другой абзац текста здесь</p>'])['updated']);
        $this->assertSame('2026-11-20', $read()['updated'], "the editor's own date is kept");
        $this->assertSame('set', $save(['title' => 'Новость', 'date' => '2026-11-01', 'updated' => '2026-11-20', 'body' => $more . '<p><img src="/a.webp" alt=""></p>'])['updated'], 'a picture that came is news');
        $this->assertSame('kept', $save(['title' => 'Новость', 'date' => '2026-11-01', 'updated' => '2026-11-20', 'body' => 'другое'], ['updated' => 'keep'])['updated']);
        $this->assertSame('2026-11-20', $read()['updated']);
        $this->assertSame('none', $this->page('p', 'page', '/p', ['title' => 'Страница'])['updated'], 'a kind without the field');
        $long = str_repeat('а ', 3000);
        $this->assertFalse(\Ramonak\Operation\Operations::revised(['body' => $long], ['body' => $long . str_repeat('б ', 10)]), 'ten new words in a long text are few');
        $this->assertTrue(\Ramonak\Operation\Operations::revised(['body' => $long], ['body' => $long . str_repeat('б ', 20)]), '1 in 100 is capped at 20 words');
    }

    public function testPublishedPageIsRenderedWithTheSeoContractAndBuilt(): void
    {
        $this->page('home', 'home', '/', ['title' => 'Бюро', 'description' => 'Адвокаты', 'body' => '<p>Текст</p>']);
        $r = $this->get('/');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('<title>Бюро</title>', $r->body);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.test/">', $r->body);
        $this->assertStringContainsString('<meta name="description" content="Адвокаты">', $r->body);
        $this->assertStringNotContainsString('noindex', $r->body);
        $this->assertStringNotContainsString('hreflang', $r->body, 'one language published: no alternates');
        $this->assertFileExists($this->dir . '/public/_cache/example.test/index.html');
        $this->assertSame($r->body, file_get_contents($this->dir . '/public/_cache/example.test/index.html'));
    }

    public function testSharedFragmentHasVersionedLocalizedContentWithoutARoute(): void
    {
        $this->page('fragment-test', 'page', '/fragment-test', ['title' => 'Page', 'body' => '<p>Page text</p>']);
        self::assertStringNotContainsString('shared-block', $this->get('/fragment-test')->body);
        $cached = $this->dir . '/public/_cache/example.test/fragment-test/index.html';
        self::assertFileExists($cached);
        $this->op('content.create', ['kind' => 'shared_block', 'item' => 'footer']);
        $a = $this->op('content.save', ['item' => 'footer', 'lang' => 'ru', 'fields' => ['body' => '<p>First</p>'], 'publish' => true]);
        self::assertFileDoesNotExist($cached, 'a page built before the fragment existed depends on its kind');
        self::assertStringContainsString('<aside class="shared-block"><p>First</p></aside>', $this->get('/fragment-test')->body);
        $b = $this->op('content.save', ['item' => 'footer', 'lang' => 'ru', 'fields' => ['body' => '<p>Second</p>']]);
        self::assertStringNotContainsString('<p>Second</p>', $this->get('/fragment-test')->body, 'draft is not public');
        $this->op('publication.publish', ['item' => 'footer', 'lang' => 'ru', 'version' => $b['version']]);
        self::assertStringContainsString('<p>Second</p>', $this->get('/fragment-test')->body);
        $this->op('publication.rollback', ['item' => 'footer', 'lang' => 'ru', 'version' => $a['version']]);
        self::assertStringContainsString('<p>First</p>', $this->get('/fragment-test')->body);
        $this->op('content.save', ['item' => 'fragment-test', 'lang' => 'en', 'fields' => ['title' => 'Page']]);
        $this->op('route.set', ['item' => 'fragment-test', 'lang' => 'en', 'path' => '/en/fragment-test']);
        $this->op('publication.publish', ['item' => 'fragment-test', 'lang' => 'en']);
        self::assertStringNotContainsString('shared-block', $this->get('/en/fragment-test')->body, 'no cross-language fallback');
        try {
            $this->op('route.set', ['item' => 'footer', 'lang' => 'ru', 'path' => '/footer']);
            self::fail('Fragment received a page route');
        } catch (OperationError $e) {
            self::assertSame('fragment_route', $e->error);
        }
        self::assertSame(404, $this->get('/footer')->status);
        $this->op('publication.unpublish', ['item' => 'footer', 'lang' => 'ru']);
        self::assertStringNotContainsString('shared-block', $this->get('/fragment-test')->body);
    }

    public function testSharedFragmentMachineTranslationRequiresReviewBeforeInclusion(): void
    {
        $this->page('fragment-test', 'page', '/fragment-test', ['title' => 'Page']);
        $this->op('content.save', ['item' => 'fragment-test', 'lang' => 'en', 'fields' => ['title' => 'English']]);
        $this->op('route.set', ['item' => 'fragment-test', 'lang' => 'en', 'path' => '/en/fragment-test']);
        $this->op('publication.publish', ['item' => 'fragment-test', 'lang' => 'en']);
        $this->op('content.create', ['kind' => 'shared_block', 'item' => 'footer']);
        $this->op('content.save', ['item' => 'footer', 'lang' => 'ru', 'fields' => ['body' => '<p>Shared text</p>'], 'publish' => true]);
        $this->k->queue->run($this->k->jobHandlers());
        $item = $this->k->db->one("SELECT id FROM item WHERE item_key = 'footer' AND site_id = ?", [$this->site->id]);
        self::assertSame('machine', $this->op('content.read', ['item' => 'footer'])['languages']['en']['latest']['origin']);
        self::assertSame(0, (int) $this->k->db->value('SELECT COUNT(*) FROM route WHERE item_id = ?', [$item['id']]));
        self::assertStringNotContainsString('shared-block', $this->get('/en/fragment-test')->body);
        foreach (['reviewer-a', 'reviewer-b'] as $reviewer) {
            $this->op('review.add', ['item' => 'footer', 'lang' => 'en', 'verdict' => 'ok_for_now'], new Actor('m-3', 'staff', $reviewer));
        }
        self::assertStringContainsString('[en] <p>Shared text</p>', $this->get('/en/fragment-test')->body);
        self::assertStringNotContainsString('/en/footer', $this->get('/sitemap.xml')->body);
    }

    public function testOptionalPrastoraAdapterRendersWithoutDuplicatingCmsAuthorities(): void
    {
        $this->homes('ru', 'en');
        $this->page('adapter-demo', 'prastora_demo', '/adapter-demo',
            ['title' => 'Prastora example', 'description' => 'A test of optional modules']);
        $body = $this->get('/adapter-demo')->body;
        $this->assertSame(1, substr_count($body, 'rel="canonical"'), 'the SEO head stays Ramonak-owned');
        $this->assertStringContainsString('href="/assets/prastora-v0.2.0/core.css"', $body);
        $this->assertStringContainsString('href="/assets/prastora-v0.2.0/modules/forms.css"', $body);
        $this->assertStringContainsString('src="/assets/prastora-v0.2.0/modules/map.js"', $body);
        $this->assertStringNotContainsString('src="/assets/prastora-v0.2.0/modules/video.js"', $body);
        $this->assertStringContainsString('data-pr-header', $body);
        $this->assertStringContainsString('data-pr-languages', $body);
        $this->assertStringContainsString('data-pr-news data-l="canvas"', $body);
        $this->assertStringContainsString('action="/_ramonak/form/contact"', $body);
        $this->assertStringContainsString('name="_back" value="/adapter-demo"', $body);
        $this->assertStringContainsString('name="website"', $body);
        $this->assertStringContainsString('id="contact-name"', $body);
    }

    public function testPrastoraNewsUsesExistingPublicationsAndCanonicalPagination(): void
    {
        $this->page('adapter-demo', 'prastora_demo', '/adapter-demo',
            ['title' => 'Prastora example', 'description' => 'News and form']);
        $this->page('news-old', 'news', '/news/old',
            ['title' => 'Old news', 'description' => 'Old summary', 'date' => '2020-01-01']);
        $this->page('news-new', 'news', '/news/new',
            ['title' => 'New news', 'description' => 'New summary', 'date' => '2026-11-01']);
        $this->page('news-mid', 'news', '/news/mid',
            ['title' => 'Middle news', 'description' => 'Middle summary', 'date' => '2023-01-01']);

        $first = $this->get('/adapter-demo')->body;
        $this->assertStringContainsString('New news', $first);
        $this->assertStringContainsString('Middle news', $first);
        $this->assertStringNotContainsString('Old news', $first);
        $this->assertStringContainsString('href="/adapter-demo?page=2"', $first);
        $this->assertStringContainsString('rel="next"', $first);
        $this->assertStringContainsString('rel="canonical" href="https://example.test/adapter-demo"', $first);
        $this->assertSame(1, substr_count($first, 'rel="canonical"'));

        $second = $this->get('/adapter-demo', query: 'page=2')->body;
        $this->assertStringContainsString('Old news', $second);
        $this->assertStringNotContainsString('New news', $second);
        $this->assertStringNotContainsString('Middle news', $second);
        $this->assertStringContainsString('rel="prev" href="/adapter-demo"', $second);
        $this->assertStringContainsString('aria-current="page">2</a>', $second);
        $this->assertStringContainsString('rel="canonical" href="https://example.test/adapter-demo?page=2"', $second);
        $this->assertSame(1, substr_count($second, 'rel="canonical"'), 'page SEO has one owner');
        $this->assertStringNotContainsString('rel="next"', $second);

        $invalid = $this->get('/adapter-demo', query: 'page=invalid')->body;
        $this->assertStringContainsString('New news', $invalid, 'non-numeric pages use the first list');
        $empty = $this->get('/adapter-demo', query: 'page=99')->body;
        $this->assertStringNotContainsString('Old news', $empty);
        $this->assertStringNotContainsString('New news', $empty);
        $this->assertStringContainsString('rel="canonical" href="https://example.test/adapter-demo?page=99"', $empty);

        $renderer = new \Ramonak\Render\Renderer(
            $this->k->db, $this->k->publication, $this->k->routes, $this->dir . '/var', false, true
        );
        foreach ([0, 101] as $bad) {
            try {
                $renderer->prastoraNewsPage($this->site, 'ru', [], $bad);
                $this->fail('out of range page sizes must be refused');
            } catch (\InvalidArgumentException $expected) {
                $this->assertNotSame('', $expected->getMessage());
            }
        }
    }

    public function testPrastoraLanguagesEnhancerRequiresSelectedCss(): void
    {
        $method = new \ReflectionMethod(\Ramonak\Render\Renderer::class, 'prastoraConfig');
        $allowed = ['base' => '/assets/pin', 'modules' => ['languages'], 'enhance' => ['languages']];
        $this->assertSame($allowed, $method->invoke(null, $allowed));
        $this->expectException(\InvalidArgumentException::class);
        $method->invoke(null, ['base' => '/assets/pin', 'modules' => ['forms'], 'enhance' => ['languages']]);
    }

    public function testPrastoraConfigRejectsUnknownOrUnselectedModules(): void
    {
        $method = new \ReflectionMethod(\Ramonak\Render\Renderer::class, 'prastoraConfig');
        $valid = ['base' => '/assets/prastora-v0.2.0', 'modules' => ['header', 'forms'], 'enhance' => ['header']];
        $this->assertSame($valid, $method->invoke(null, $valid));
        foreach ([
            ['base' => 'javascript:invalid', 'modules' => ['header']],
            ['base' => '/assets/../unsafe', 'modules' => ['header']],
            ['base' => '/assets/pin', 'modules' => ['unknown']],
            ['base' => '/assets/pin', 'modules' => [['header']]],
            ['base' => '/assets/pin', 'modules' => ['header', 'header']],
            ['base' => '/assets/pin', 'modules' => ['forms'], 'enhance' => ['video']],
        ] as $invalid) {
            try {
                $method->invoke(null, $invalid);
                $this->fail('invalid module configuration should be rejected');
            } catch (\InvalidArgumentException $expected) {
                $this->assertNotSame('', $expected->getMessage());
            }
        }
    }

    public function testDraftsAreNotPublicAndRollbackRepublishesTheEarlierVersion(): void
    {
        $this->page('about', 'page', '/about-us', ['title' => 'О нас v1'], publish: false);
        $this->assertSame(404, $this->get('/about-us')->status, 'a draft is not public');
        $this->op('publication.publish', ['item' => 'about', 'lang' => 'ru']);
        $this->assertStringContainsString('О нас v1', $this->get('/about-us')->body);
        $this->op('content.save', ['item' => 'about', 'lang' => 'ru', 'fields' => ['title' => 'О нас v2'], 'publish' => true]);
        $this->assertStringContainsString('О нас v2', $this->get('/about-us')->body);
        $this->assertFileExists($this->dir . '/public/_cache/example.test/about-us/index.html');
        $back = $this->op('publication.rollback', ['item' => 'about', 'lang' => 'ru']);
        $this->assertSame(1, $back['pages_removed']);
        $this->assertStringContainsString('О нас v1', $this->get('/about-us')->body);
        $read = $this->op('content.read', ['item' => 'about']);
        $this->assertSame(3, count($read['languages']['ru']['history']), 'every publication is kept');
    }

    public function testAddressesKeepAnswering(): void
    {
        $this->page('asylum', 'page', '/services/asylum', ['title' => 'Убежище']);
        $this->assertSame(200, $this->get('/services/asylum')->status);
        $slash = $this->get('/services/asylum/');
        $this->assertSame([301, 'https://example.test/services/asylum'], [$slash->status, $slash->headers['Location']]);
        $alias = $this->get('/services/asylum', 'www.example.test');
        $this->assertSame([301, 'https://example.test/services/asylum'], [$alias->status, $alias->headers['Location']]);
        $this->op('route.set', ['item' => 'asylum', 'lang' => 'ru', 'path' => '/uslugi/ubezhishhe']);
        $this->op('route.set', ['item' => 'asylum', 'lang' => 'ru', 'path' => '/uslugi/asylum']);
        foreach (['/services/asylum', '/uslugi/ubezhishhe'] as $old) {
            $r = $this->get($old);
            $this->assertSame([301, 'https://example.test/uslugi/asylum'], [$r->status, $r->headers['Location']], "{$old} leads straight to the newest path");
        }
        $import = $this->op('redirect.import', ['redirects' => [['path' => '/services/services/asylum', 'target' => '/uslugi/asylum'],
            ['path' => '/old-page', 'status' => 410], ['path' => '/uslugi/asylum', 'target' => '/x']]]);
        $this->assertSame(2, $import['imported']);
        $this->assertSame('path_taken', $import['refused'][0]['error'], 'a redirect never hides a page');
        $this->assertSame(410, $this->get('/old-page')->status);
        $old = $this->get('/services/services/asylum/');
        $this->assertSame([301, 'https://example.test/uslugi/asylum'], [$old->status, $old->headers['Location']],
            'an old address with a slash at its end is redirected in one hop, as search engines need');
        $this->homes('ru', 'en');
        $missing = $this->get('/be/nothing-here');
        $this->assertSame(404, $missing->status);
        $this->assertStringContainsString('<a href="/">ru</a> <a href="/be" aria-current="true">be</a> <a href="/en">en</a>', $missing->body,
            'a missing page switches language to the home of each language that has one');
        $this->assertSame(405, $this->get('/uslugi/asylum', method: 'DELETE')->status);
    }

    public function testAPagePastTheLastOfAListIsNotFound(): void
    {
        $this->page('home', 'home', '/', ['title' => 'Бюро']);
        $this->assertSame(200, $this->get('/', query: 'page=1')->status);
        $past = $this->get('/', query: 'page=2');
        $this->assertSame(404, $past->status, 'not_found() in the template: the page has no second page of news');
        $this->assertStringContainsString('<h1>404</h1>', $past->body);
        $this->assertSame(404, $this->get('/', query: 'page=x')->status);
        // a missing page names no canonical address: it has none
        $this->assertStringNotContainsString('rel="canonical"', $past->body);
        $this->assertStringNotContainsString('og:url', $past->body);
    }

    public function testAnUnpublishedItemIsDeletedForGood(): void
    {
        $this->page('old', 'page', '/old', ['title' => 'Старая']);
        $this->op('route.set', ['item' => 'old', 'lang' => 'en', 'path' => '/en/old']);
        $this->op('content.save', ['item' => 'old', 'lang' => 'en', 'fields' => ['title' => 'Old'], 'publish' => true]);
        $this->assertSame(200, $this->get('/en/old')->status);
        try {
            $this->op('content.delete', ['item' => 'old']);
            $this->fail('a published item is not deleted');
        } catch (OperationError $e) {
            $this->assertSame('item_published', $e->error);
        }
        $this->op('publication.unpublish', ['item' => 'old', 'lang' => 'ru']);
        $this->op('publication.unpublish', ['item' => 'old', 'lang' => 'en']);
        $done = $this->op('content.delete', ['item' => 'old']);
        $this->assertTrue($done['deleted']);
        $this->assertSame(2, $done['versions']);
        $this->assertSame(404, $this->get('/old')->status);
        $this->assertSame(404, $this->get('/en/old')->status);
        try {
            $this->op('content.read', ['item' => 'old']);
            $this->fail('a deleted item is gone');
        } catch (OperationError $e) {
            $this->assertSame('item_unknown', $e->error);
        }
        $this->page('old', 'page', '/old', ['title' => 'Новая']);
        $this->assertSame(200, $this->get('/old')->status, 'its key and address are free again');
    }

    public function testListsAreRebuiltWhenAnItemOfTheirKindIsPublished(): void
    {
        $this->page('home', 'home', '/', ['title' => 'Бюро']);
        $this->page('n1', 'news', '/news/one', ['title' => 'Первая', 'date' => '2026-11-01']);
        $this->assertStringContainsString('Первая', $this->get('/')->body);
        $this->get('/news/one');
        $this->assertFileExists($this->dir . '/public/_cache/example.test/index.html');
        $this->page('n2', 'news', '/news/two', ['title' => 'Вторая', 'date' => '2026-11-02']);
        $this->assertFileDoesNotExist($this->dir . '/public/_cache/example.test/index.html', 'the list page went with the new item of its kind');
        $this->assertStringContainsString('Вторая', $this->get('/')->body);
        $this->assertFileExists($this->dir . '/public/_cache/example.test/news/one/index.html', 'a page that lists nothing stays built');
    }

    public function testItemsAreOrderedByTheirOwnDateWhenAsked(): void
    {
        // news moved from an old site in one day: published here in any order, read by the date each was written
        $this->page('n1', 'news', '/news/later', ['title' => 'Позже', 'date' => '2021-05-14']);
        $this->page('n2', 'news', '/news/earlier', ['title' => 'Раньше', 'date' => '2017-04-21']);
        $this->page('n3', 'news', '/news/middle', ['title' => 'Между', 'date' => '2018-04-28']);
        $r = new \Ramonak\Render\Renderer($this->k->db, $this->k->publication, $this->k->routes, $this->dir . '/var', false, true);
        $this->assertSame(['n1', 'n3', 'n2'], array_column($r->items($this->site, 'ru', 'news', ['order' => 'date']), 'key'));
        $this->assertSame(['n3', 'n2', 'n1'], array_column($r->items($this->site, 'ru', 'news'), 'key'), 'newest is the order of publication here');
        $this->assertSame(['n1'], array_column($r->items($this->site, 'ru', 'news', ['order' => 'date', 'limit' => 1]), 'key'));
    }

    public function testAPersonOfTheSiteIsOnePersonOnEveryPage(): void
    {
        $ld = fn (string $path) => json_decode(preg_replace('#^.*<script type="application/ld\+json">(.*?)</script>.*$#s', '$1', $this->get($path)->body), true)['@graph'] ?? [];
        $this->page('about', 'page', '/about', ['title' => 'Обо мне']);
        $this->page('n1', 'news', '/news/one', ['title' => 'Дело', 'date' => '2021-05-14', 'author' => 'Анна (Ганна) Петрова']);
        $this->page('n2', 'news', '/news/two', ['title' => 'Другое', 'date' => '2021-05-15', 'author' => 'Иван Иванов']);
        $about = $ld('/about');
        $this->assertSame(['Person', 'https://example.test/#anna', 'Анна Петрова', 'https://example.test/about', 'Адвокат', 'https://example.test/assets/anna.webp'],
            [$about[0]['@type'], $about[0]['@id'], $about[0]['name'], $about[0]['url'], $about[0]['jobTitle'], $about[0]['image']], 'the page about a person gives them in full');
        // the same author and date as meta tags, for services that read no JSON-LD; a page that names none carries none
        $one = $this->get('/news/one')->body;
        $this->assertStringContainsString('<meta name="author" content="Анна Петрова">', $one);
        $this->assertStringContainsString('<meta property="article:published_time" content="2021-05-14">', $one);
        $this->assertDoesNotMatchRegularExpression('/name="author"|article:/', $this->get('/about')->body);
        $author = $ld('/news/one')[0]['author'];
        $this->assertSame(['@type' => 'Person', '@id' => 'https://example.test/#anna', 'name' => 'Анна Петрова', 'url' => 'https://example.test/about'], $author,
            'any form of the name is the same person, by one @id');
        $this->assertSame(['@type' => 'Person', 'name' => 'Иван Иванов'], $ld('/news/two')[0]['author'], 'an author the site does not describe stays a name');
    }

    public function testMachineTranslationIsPublishedUntilAnEditedVersionReplacesIt(): void
    {
        $published = $this->page('asylum', 'page', '/services/asylum', ['title' => 'Убежище', 'body' => '<p>Да</p>']);
        $this->assertSame(['be', 'en'], $published['publication']['translations_queued']);
        $this->k->queue->run($this->k->jobHandlers());
        $en = $this->get('/en/services/asylum');
        $this->assertSame(200, $en->status);
        $this->assertStringContainsString('[en] Убежище', $en->body);
        $this->assertSame(['экстрадиция' => 'extradition'], $this->glossaries['ru>en'], 'the glossary of the direction goes to the translator');
        $this->assertSame([], $this->glossaries['ru>be'], 'a direction without a glossary gets none');
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $en->body, 'a machine translation is closed until reviewed');
        $this->assertStringNotContainsString('hreflang', $en->body);
        $this->assertStringNotContainsString('/en/services/asylum', $this->get('/sitemap.xml')->body);
        // two distinct reviewers open it (machine_reviews: 2); one is not enough
        foreach (['be', 'en'] as $lang) {
            $this->op('review.add', ['item' => 'asylum', 'lang' => $lang, 'verdict' => 'ok_for_now'], new Actor('m-3', 'staff', 'reviewer-a'));
        }
        $this->assertStringContainsString('noindex', $this->get('/en/services/asylum')->body);
        foreach (['be', 'en'] as $lang) {
            $this->op('review.add', ['item' => 'asylum', 'lang' => $lang, 'verdict' => 'ok_for_now'], new Actor('m-3', 'staff', 'reviewer-b'));
        }
        $en = $this->get('/en/services/asylum');
        $this->assertStringNotContainsString('noindex', $en->body);
        $this->assertStringContainsString('/en/services/asylum', $this->get('/sitemap.xml')->body);
        $this->assertStringContainsString('hreflang="be" href="https://example.test/be/services/asylum"', $en->body);
        $this->assertStringContainsString('hreflang="x-default" href="https://example.test/services/asylum"', $en->body);
        // an edited English text replaces the machine one and is not overwritten by the next source version
        $this->op('content.save', ['item' => 'asylum', 'lang' => 'en', 'fields' => ['title' => 'Asylum'], 'publish' => true]);
        $this->assertStringContainsString('Asylum', $this->get('/en/services/asylum')->body);
        $again = $this->op('content.save', ['item' => 'asylum', 'lang' => 'ru', 'fields' => ['title' => 'Убежище 2'], 'publish' => true]);
        $this->assertSame(['be'], $again['publication']['translations_queued']);
        $this->k->queue->run($this->k->jobHandlers());
        $this->assertStringContainsString('Asylum', $this->get('/en/services/asylum')->body);
        $this->assertStringContainsString('[be] Убежище 2', $this->get('/be/services/asylum')->body);
        $this->assertTrue($this->op('content.read', ['item' => 'asylum'])['languages']['en']['latest']['stale'], 'the edited translation is marked stale');
    }

    public function testAnyLanguageCanBeTheSourceAndTheOthersAreTranslated(): void
    {
        $this->op('content.create', ['item' => 'interview', 'kind' => 'page', 'lang' => 'en', 'path' => '/en/interview']);
        $published = $this->op('content.save', ['item' => 'interview', 'lang' => 'en', 'fields' => ['title' => 'Interview'], 'publish' => true]);
        $this->assertSame('source', $published['origin'], 'the first text of an item is its source, in whatever language');
        $this->assertSame(['ru', 'be'], $published['publication']['translations_queued']);
        $this->k->queue->run($this->k->jobHandlers());
        $this->assertStringContainsString('[ru] Interview', $this->get('/interview')->body, 'the Russian path is the source path without its prefix');
        $this->assertStringContainsString('[be] Interview', $this->get('/be/interview')->body);
        $this->assertSame([], $this->glossaries['en>ru'], 'the glossary of ru to en is not used from en');
        $ru = $this->op('content.save', ['item' => 'interview', 'lang' => 'ru', 'fields' => ['title' => 'Интервью']]);
        $this->assertSame('edited', $ru['origin'], 'a text in another language is a translation');
    }

    public function testEveryLanguageHasItsPrefixAndTheRootChoosesForTheVisitor(): void
    {
        $this->site = $this->k->sites->sync('prefixed');
        $get = fn (string $path, string $accept = '') => $this->k->handle(new Request('GET', 'prefixed.test', $path, '', $accept === '' ? [] : ['accept-language' => $accept]));
        $this->op('content.create', ['item' => 'home', 'kind' => 'home', 'lang' => 'ru', 'path' => '/ru']);
        $this->op('content.save', ['item' => 'home', 'lang' => 'ru', 'fields' => ['title' => 'Бюро'], 'publish' => true]);
        $this->op('content.create', ['item' => 'asylum', 'kind' => 'page', 'lang' => 'ru', 'path' => '/ru/services/asylum']);
        $this->op('content.save', ['item' => 'asylum', 'lang' => 'ru', 'fields' => ['title' => 'Убежище'], 'publish' => true]);
        $this->k->queue->run($this->k->jobHandlers());
        foreach (['' => '/en', 'ru-RU,ru;q=0.9,en;q=0.8' => '/ru', 'de-DE,de;q=0.9,be;q=0.5' => '/be', 'fr' => '/en', 'en;q=0.1,ru;q=0.2' => '/ru'] as $accept => $to) {
            $r = $get('/', $accept);
            $this->assertSame([302, 'https://prefixed.test' . $to, 'Accept-Language'], [$r->status, $r->headers['Location'], $r->headers['Vary']], "Accept-Language: {$accept}");
        }
        $this->assertFileDoesNotExist($this->dir . '/public/_cache/prefixed.test/index.html', 'the root is never a built file');
        $home = $get('/ru')->body;
        $this->assertStringContainsString('hreflang="x-default" href="https://prefixed.test/"', $home, 'the home pages point x-default to the root');
        $page = $get('/en/services/asylum');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('hreflang="x-default" href="https://prefixed.test/en/services/asylum"', $page->body, 'other pages: the English one');
        // the old unprefixed addresses lead to the Russian pages
        $this->op('redirect.import', ['redirects' => [['path' => '/services/asylum', 'target' => '/ru/services/asylum']]]);
        $old = $get('/services/asylum');
        $this->assertSame([301, 'https://prefixed.test/ru/services/asylum'], [$old->status, $old->headers['Location']]);
    }

    public function testAReviewThatFindsWorkClosesTheTranslationAgain(): void
    {
        $this->page('asylum', 'page', '/services/asylum', ['title' => 'Убежище']);
        $this->k->queue->run($this->k->jobHandlers());
        foreach (['a', 'b'] as $r) {
            $this->op('review.add', ['item' => 'asylum', 'lang' => 'en', 'verdict' => 'ok_for_now'], new Actor('m-3', 'staff', $r));
        }
        $this->assertStringNotContainsString('noindex', $this->get('/en/services/asylum')->body);
        $this->op('review.add', ['item' => 'asylum', 'lang' => 'en', 'verdict' => 'needs_work', 'note' => 'term'], new Actor('m-3', 'staff', 'c'));
        $this->assertStringContainsString('noindex', $this->get('/en/services/asylum')->body);
    }

    public function testScheduledPublicationAndTheDateOfAnArticle(): void
    {
        $this->op('content.create', ['item' => 'n1', 'kind' => 'news', 'lang' => 'ru', 'path' => '/news/old-case']);
        $this->op('content.save', ['item' => 'n1', 'lang' => 'ru', 'fields' => ['title' => 'Дело', 'date' => '2019-03-04', 'author' => 'Анна']]);
        try {
            $this->op('publication.publish', ['item' => 'n1', 'lang' => 'ru', 'at' => time() - 10]);
            $this->fail('a past time is refused');
        } catch (OperationError $e) {
            $this->assertSame('at_invalid', $e->error);
        }
        $s = $this->op('publication.publish', ['item' => 'n1', 'lang' => 'ru', 'at' => gmdate('c', time() + 3600)]);
        $this->assertSame(404, $this->get('/news/old-case')->status, 'not public before its time');
        $this->k->queue->run($this->k->jobHandlers());
        $this->assertSame(404, $this->get('/news/old-case')->status);
        $this->k->db->exec('UPDATE job SET run_after = ? WHERE id = ?', [time() - 1, $s['scheduled']]);
        $this->k->queue->run($this->k->jobHandlers());
        $page = $this->get('/news/old-case');
        $this->assertSame(200, $page->status);
        $ld = json_decode(preg_replace('#^.*<script type="application/ld\+json">(.*?)</script>.*$#s', '$1', $page->body), true);
        $article = $ld['@graph'][0];
        $this->assertSame(['NewsArticle', '2019-03-04', 'Анна', 'Organization', 'Пример'], [$article['@type'], $article['datePublished'], $article['author']['name'], $article['publisher']['@type'], $article['publisher']['name']],
            'the date of the article is its own field; the record of when it was published stays true');
        $this->assertSame('2019-03-04', $article['dateModified'], 'moved or republished, a material keeps its own date');
        $this->op('content.save', ['item' => 'n1', 'lang' => 'ru', 'fields' => ['title' => 'Дело', 'date' => '2019-03-04', 'updated' => '2026-11-14', 'author' => 'Анна'], 'publish' => true]);
        $ld = json_decode(preg_replace('#^.*<script type="application/ld\+json">(.*?)</script>.*$#s', '$1', $this->get('/news/old-case')->body), true);
        $this->assertSame(['2019-03-04', '2026-11-14'], [$ld['@graph'][0]['datePublished'], $ld['@graph'][0]['dateModified']], 'a revision in substance dates itself');
        $s2 = $this->op('publication.schedule', ['item' => 'n1', 'lang' => 'ru', 'at' => time() + 600]);
        $this->assertSame($s2['scheduled'], $this->op('publication.unschedule', ['job' => $s2['scheduled']])['cancelled']);
    }

    public function testOneSchemeOneCaseAndIndexNow(): void
    {
        $this->page('asylum', 'page', '/services/asylum', ['title' => 'Убежище']);
        $http = $this->k->handle(new Request('GET', 'example.test', '/services/asylum', '', [], '', false));
        $this->assertSame([301, 'https://example.test/services/asylum'], [$http->status, $http->headers['Location']]);
        $caps = $this->get('/Services/Asylum');
        $this->assertSame([301, 'https://example.test/services/asylum'], [$caps->status, $caps->headers['Location']]);
        $sent = [];
        $this->k->indexNow = function (array $job) use (&$sent): string { $sent[] = $job['paths']; return 'sent'; };
        $this->k->queue->run($this->k->jobHandlers());
        $this->assertContains(['/services/asylum'], $sent, 'a publication tells IndexNow');
    }

    public function testAPersonPageNamesThePersonForSearchEngines(): void
    {
        $this->op('content.create', ['item' => 'michalevic', 'kind' => 'person', 'lang' => 'en', 'path' => '/en/ales-michalevic']);
        $this->op('content.save', ['item' => 'michalevic', 'lang' => 'en', 'publish' => true, 'fields' => ['title' => 'Ales (Alaksiej) Michalevic',
            'job_title' => 'Lawyer', 'same_as' => ['https://en.wikipedia.org/wiki/Ales_Michalevic']]]);
        $body = $this->get('/en/ales-michalevic')->body;
        $ld = json_decode(preg_replace('#^.*<script type="application/ld\+json">(.*?)</script>.*$#s', '$1', $body), true);
        $page = $ld['@graph'][0];
        $this->assertSame(['ProfilePage', 'Person', 'Ales (Alaksiej) Michalevic', ['https://en.wikipedia.org/wiki/Ales_Michalevic'], 'Example'],
            [$page['@type'], $page['mainEntity']['@type'], $page['mainEntity']['name'], $page['mainEntity']['sameAs'], $page['mainEntity']['worksFor']['name']],
            'the organization speaks the language of the page');
    }

    public function testAnOldAddressUnderAPrefixOrGluedToAnotherLeadsWhereTheOldOneDoes(): void
    {
        $this->page('asylum', 'page', '/uslugi/asylum', ['title' => 'Убежище']);
        $this->op('redirect.import', ['redirects' => [['path' => '/services/asylum', 'target' => '/uslugi/asylum'],
            ['path' => '/news', 'target' => '/uslugi/asylum'], ['path' => '/news/cat/gone-item', 'status' => 410]]]);
        // the old engine served every page under /en/ too, and glued relative links to the page they stood on
        foreach (['/en/services/asylum', '/news/news/services/asylum', '/news/cat/services/asylum/', '/news/news', '/en/news'] as $old) {
            $r = $this->get($old);
            $this->assertSame([301, 'https://example.test/uslugi/asylum'], [$r->status, $r->headers['Location'] ?? null], $old);
        }
        $this->assertSame(410, $this->get('/en/news/cat/gone-item')->status, 'gone under a prefix too');
        $this->assertSame(404, $this->get('/somewhere/news')->status, 'one segment is guessed only after a language or itself');
        $this->assertSame(404, $this->get('/x/uslugi/asylum')->status, "a page answers only at its own address");
        $this->assertSame(404, $this->get('/en/nothing')->status);
    }

    public function testEachLanguageHasAFeedOfItsNewestNews(): void
    {
        $this->page('n1', 'news', '/news/first', ['title' => 'Первая & <новость>', 'description' => '<p>Кратко &amp; ясно</p>', 'date' => '2026-11-01', 'body' => '<p>x</p>']);
        $this->page('n2', 'news', '/news/second', ['title' => 'Вторая', 'date' => '2026-12-01', 'body' => '<p>y</p>']);
        $this->page('n3', 'news', '/news/draft', ['title' => 'Черновик', 'date' => '2026-12-05'], false);
        $this->page('p', 'page', '/p', ['title' => 'Страница']);
        $r = $this->get('/feed.xml');
        $this->assertSame([200, 'application/rss+xml; charset=utf-8'], [$r->status, $r->headers['Content-Type']]);
        $xml = simplexml_load_string($r->body);
        $this->assertNotFalse($xml, 'well-formed');
        $this->assertSame('Пример: новости', (string) $xml->channel->title);
        $items = [];
        foreach ($xml->channel->item as $i) {
            $items[] = [(string) $i->title, (string) $i->link, substr((string) $i->pubDate, 5, 11), (string) $i->description];
        }
        $this->assertSame([['Вторая', 'https://example.test/news/second', '01 Dec 2026', ''],
            ['Первая & <новость>', 'https://example.test/news/first', '01 Nov 2026', 'Кратко & ясно']], $items,
            'the newest by their own date, the published only, pages of other kinds left out');
        $en = simplexml_load_string($this->get('/en/feed.xml')->body);
        $this->assertSame(['Example: news', 0], [(string) $en->channel->title, count($en->channel->item)], 'each language its own');
        $this->assertStringContainsString('<link rel="alternate" type="application/rss+xml" title="Пример: новости" href="https://example.test/feed.xml">',
            $this->get('/p')->body, 'every page names the feed of its language');
    }

    public function testTheAuditFindsWhatASearchEngineWould(): void
    {
        $this->page('home', 'home', '/', ['title' => 'Бюро', 'description' => 'Адвокаты']);
        $this->page('a', 'page', '/a', ['title' => 'Убежище', 'description' => 'x', 'body' => '<a href="/b">b</a> <a href="/gone">g</a> <a href="https://example.test/old">o</a>']);
        $this->page('b', 'page', '/b', ['title' => 'убежище', 'body' => str_repeat('x', 10)]);
        $this->op('redirect.set', ['path' => '/old', 'target' => '/b']);
        $this->op('redirect.set', ['path' => '/never', 'target' => '/b']);
        $this->assertSame(301, $this->get('/never')->status);
        $this->op('redirect.delete', ['path' => '/never']);
        $this->assertSame(404, $this->get('/never')->status, 'a deleted redirect answers as if it had never been');
        try {
            $this->op('redirect.delete', ['path' => '/b']);
            $this->fail('a path that leads to an item is not a redirect');
        } catch (\Ramonak\OperationError $e) {
            $this->assertSame('not_a_redirect', $e->error);
        }
        $issues = $this->op('seo.audit', [])['issues'];
        $this->assertSame([['from' => '/a', 'to' => '/gone']], $issues['broken_links']);
        $this->assertSame([['from' => '/a', 'to' => '/old']], $issues['links_through_redirect']);
        $this->assertSame([['/a', '/b']], $issues['title_duplicate']);
        $this->assertSame(['/b'], $issues['description_missing']);
        $this->assertSame(['/a'], $issues['orphans']);
        $robots = $this->get('/robots.txt')->body;
        $this->assertStringContainsString('Clean-param: utm_source&', $robots);
        $this->assertSame('max-age=31536000', $this->get('/a')->headers['Strict-Transport-Security']);
        $this->assertSame('same-origin', $this->get('/a')->headers['Cross-Origin-Opener-Policy']);
        // the head brings the reader's saved colour scheme before the first paint
        $this->assertStringContainsString("localStorage.getItem('prastora.theme')", $this->get('/a')->body);
        $this->assertStringContainsString('<meta property="og:type" content="website">', $this->get('/a')->body);
    }

    public function testExperimentalInstallationIsClosedToIndexing(): void
    {
        $this->page('home', 'home', '/', ['title' => 'Бюро']);
        $this->assertStringContainsString('<loc>https://example.test/</loc>', $this->get('/sitemap.xml')->body);
        $this->assertStringContainsString('Sitemap: https://example.test/sitemap.xml', $this->get('/robots.txt')->body);
        $this->k = $this->kernel(experimental: true);
        $r = $this->get('/');
        $this->assertSame('noindex, nofollow', $r->headers['X-Robots-Tag']);
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $r->body);
        $this->assertStringNotContainsString('<loc>', $this->get('/sitemap.xml')->body);
        $this->assertStringContainsString('Disallow: /', $this->get('/robots.txt')->body);
    }

    public function testLevelsAndFieldsAreChecked(): void
    {
        $staff = new Actor('m-2', 'staff');
        $this->page('about', 'page', '/about-us', ['title' => 'О нас'], publish: false);
        $this->op('content.save', ['item' => 'about', 'lang' => 'ru', 'fields' => ['title' => 'Черновик']], $staff);
        try {
            $this->op('publication.publish', ['item' => 'about', 'lang' => 'ru'], $staff);
            $this->fail('staff cannot publish');
        } catch (OperationError $e) {
            $this->assertSame('operation_forbidden', $e->error);
        }
        foreach ([[['title' => 'x', 'colour' => 'red'], 'field_unknown'], [['body' => 'x'], 'field_required']] as [$fields, $error]) {
            try {
                $this->op('content.save', ['item' => 'about', 'lang' => 'ru', 'fields' => $fields]);
                $this->fail($error);
            } catch (OperationError $e) {
                $this->assertSame($error, $e->error);
            }
        }
        try {
            $this->op('content.save', ['item' => 'about', 'lang' => 'ru', 'fields' => ['title' => 'x'], 'origin' => 'machine']);
            $this->fail('machine versions come from the job only');
        } catch (OperationError $e) {
            $this->assertSame('origin_invalid', $e->error);
        }
        $events = $this->op('event.list', []);
        $this->assertGreaterThanOrEqual(3, count($events['events']));
    }

    public function testBridgeAcceptsOnlySignedFreshUnrepeatedRequests(): void
    {
        $key = str_repeat('k', 40);
        $call = function (array $body, array $actor, ?string $signWith = null, ?int $time = null, ?string $nonce = null) use ($key): Response {
            $json = json_encode($body);
            $time ??= time();
            $nonce ??= bin2hex(random_bytes(12));
            $actorHeader = rtrim(strtr(base64_encode(json_encode($actor)), '+/', '-_'), '=');
            $sig = Bridge::sign($signWith ?? $key, 'POST', 'example.test', '/_ramonak/api', $time, $nonce, $actorHeader, $json);
            return $this->k->handle(new Request('POST', 'example.test', '/_ramonak/api', '', ['x-ramonak-time' => (string) $time,
                'x-ramonak-nonce' => $nonce, 'x-ramonak-actor' => $actorHeader, 'x-ramonak-signature' => $sig], $json));
        };
        $admin = ['member' => 'm-1', 'level' => 'administrator', 'agent' => 'claude'];
        $ok = $call(['operation' => 'site.status', 'input' => []], $admin);
        $this->assertSame(200, $ok->status, $ok->body);
        $this->assertSame('example', json_decode($ok->body, true)['result']['site']);
        $this->assertSame(401, $call(['operation' => 'site.status'], $admin, signWith: str_repeat('z', 40))->status);
        $this->assertSame(401, $call(['operation' => 'site.status'], $admin, time: time() - 600)->status);
        $nonce = bin2hex(random_bytes(12));
        $this->assertSame(200, $call(['operation' => 'site.status'], $admin, nonce: $nonce)->status);
        $this->assertSame('nonce_reused', json_decode($call(['operation' => 'site.status'], $admin, nonce: $nonce)->body, true)['error']);
        $denied = $call(['operation' => 'cache.purge'], ['member' => 'm-2', 'level' => 'staff']);
        $this->assertSame([403, 'operation_forbidden'], [$denied->status, json_decode($denied->body, true)['error']]);
    }

    public function testMigrationsRunOnce(): void
    {
        $this->assertSame([], $this->k->migrate());
    }
}
