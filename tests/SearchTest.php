<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Http\Response;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\Search\Belarusian;
use Ramonak\Search\Embedder;
use Ramonak\Search\Meaning;
use Ramonak\Search\English;
use Ramonak\Search\Russian;
use Ramonak\Search\Text;
use Ramonak\Site;

/** The search of a site end to end on SQLite with the example site: the index, the results page and the tools for agents. */
final class SearchTest extends TestCase
{
    private string $dir;
    private Kernel $k;
    private Site $site;
    private Actor $agent;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-search-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false,
            'template_auto_reload' => true]));
        $this->k->migrate();
        $this->site = $this->k->sites->sync('example');
        $this->agent = new Actor('m-1', 'trusted', 'claude');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function op(string $name, array $input): array
    {
        return $this->k->operations->run($this->site, $this->agent, $name, $input);
    }

    private function page(string $key, string $path, array $fields, string $kind = 'page', string $lang = 'ru'): void
    {
        $this->op('content.create', ['item' => $key, 'kind' => $kind, 'lang' => $lang, 'path' => $path]);
        $this->op('content.save', ['item' => $key, 'lang' => $lang, 'fields' => $fields, 'publish' => true]);
    }

    private function get(string $path, string $query = ''): Response
    {
        return $this->k->handle(new Request('GET', 'example.test', $path, $query));
    }

    private function mcp(array $message): Response
    {
        return $this->k->handle(new Request('POST', 'example.test', '/_ramonak/mcp', '', ['content-type' => 'application/json'],
            json_encode($message, JSON_UNESCAPED_UNICODE)));
    }

    private function fixture(): void
    {
        $this->page('extradition', '/extradition', ['title' => 'Экстрадиция', 'description' => 'Как защититься от выдачи',
            'body' => '<h2>Что делать</h2><p>Защита от экстрадиции начинается с проверки запроса.</p><!-- служебное --><script>var x = "интерпол";</script>']);
        $this->page('interpol', '/interpol', ['title' => 'Розыск через Интерпол', 'body' => '<p>Красное уведомление и экстрадиция: как оспорить розыск.</p>']);
        $this->page('demo', '/demo', ['title' => 'Экстрадиция в примере'], 'prastora_demo');
        $this->k->search->sync();
    }

    public function testPublishedPagesAreFoundInAnyFormOfTheirWords(): void
    {
        $this->fixture();
        $found = $this->k->search->search($this->site, 'ru', 'экстрадицию');
        $this->assertSame(['/extradition', '/interpol'], array_column($found['results'], 'path'), 'a word of the title weighs more than one of the text');
        $this->assertStringContainsString('<mark>экстрадиции</mark>', $found['results'][0]['snippet']);
        $this->assertSame('<mark>Экстрадиция</mark>', $found['results'][0]['title_html']);
        $this->assertSame('https://example.test/extradition', $found['results'][0]['url']);
        $this->assertSame(1, $this->k->search->search($this->site, 'ru', 'розыска')['total']);
        $this->assertSame(['/interpol'], array_column($this->k->search->search($this->site, 'ru', 'интерпол служебное')['results'], 'path'),
            'comments and scripts are not text');
        $this->assertSame(0, $this->k->search->search($this->site, 'ru', 'примере')['total'], 'an excluded kind is not searched');
        $wider = $this->k->search->search($this->site, 'en', 'экстрадиция');
        $this->assertTrue($wider['wider'], 'nothing in English: the other languages, said so');
        $this->assertSame(2, $wider['total']);
        $this->page('extradition-en', '/en/extradition', ['title' => 'Extradition'], 'page', 'en');
        $this->k->search->sync();
        $own = $this->k->search->search($this->site, 'en', 'extradition');
        $this->assertSame([false, ['/en/extradition']], [$own['wider'], array_column($own['results'], 'path')], 'a language finds its own pages first');
        $this->assertSame(0, $this->k->search->search($this->site, 'ru', '')['total']);
    }

    public function testTheSiteWeighsItsKinds(): void
    {
        $this->fixture();
        $this->page('news-1', '/news-1', ['title' => 'Интерпол сегодня', 'body' => '<p>Интерпол, Интерпол и розыск.</p>'], 'news');
        $this->k->search->sync();
        $this->assertSame('/news-1', $this->k->search->search($this->site, 'ru', 'интерпол сегодня')['results'][0]['path']);
        $declaration = json_decode((string) file_get_contents(dirname(__DIR__) . '/examples/sites/example/site.json'), true);
        $declaration['search']['boost'] = ['page' => 1000];
        $site = new Site($this->site->id, $this->site->key, $this->site->defaultLanguage, $this->site->indexable, $this->site->languages,
            $this->site->domains, $declaration, $this->site->dir);
        $this->assertSame('/interpol', $this->k->search->search($site, 'ru', 'интерпол')['results'][0]['path'], 'search.boost lifts a kind');
    }

    public function testTheIndexFollowsPublicationsMovesAndRemovals(): void
    {
        $this->fixture();
        $this->assertSame(['indexed' => 0, 'removed' => 0], $this->k->search->sync(), 'nothing changed, nothing done');
        $this->op('content.save', ['item' => 'interpol', 'lang' => 'ru', 'fields' => ['title' => 'Розыск', 'body' => '<p>Только розыск.</p>'], 'publish' => true]);
        $this->op('route.set', ['item' => 'extradition', 'lang' => 'ru', 'path' => '/vydacha']);
        $this->assertSame(['indexed' => 2, 'removed' => 0], $this->k->search->sync());
        $this->assertSame(['/vydacha'], array_column($this->k->search->search($this->site, 'ru', 'экстрадиция')['results'], 'path'));
        $this->op('publication.unpublish', ['item' => 'extradition', 'lang' => 'ru']);
        $this->assertSame(['indexed' => 0, 'removed' => 1], $this->k->search->sync());
        $this->assertSame(0, $this->k->search->search($this->site, 'ru', 'экстрадиция')['total']);
        $this->op('content.delete', ['item' => 'extradition']);
        $this->op('publication.unpublish', ['item' => 'interpol', 'lang' => 'ru']);
        $this->op('content.delete', ['item' => 'interpol']);
        $this->assertSame(['indexed' => 0, 'removed' => 1], $this->k->search->sync());
        $this->assertSame(0, (int) $this->k->db->value('SELECT COUNT(*) FROM search_doc'));
        $this->assertSame(0, (int) $this->k->db->value('SELECT COUNT(*) FROM search_terms'));
    }

    public function testTheResultsPageIsTheSitesOwnAndClosedToSearchEngines(): void
    {
        $this->fixture();
        $this->op('content.import', ['items' => [['item' => 'home', 'kind' => 'home', 'lang' => 'en', 'path' => '/en', 'fields' => ['title' => 'Home'], 'publish' => true]]]);
        $r = $this->get('/search', 'q=' . rawurlencode('экстрадиция'));
        $this->assertSame(200, $r->status);
        $this->assertSame('noindex, follow', $r->headers['X-Robots-Tag']);
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $r->body);
        $this->assertStringContainsString('<title>Поиск: экстрадиция | Пример</title>', $r->body);
        $this->assertStringContainsString('data-found="2"', $r->body);
        $this->assertStringContainsString('<a href="/extradition"><mark>Экстрадиция</mark></a>', $r->body);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.test/search">', $r->body);
        $this->assertDirectoryDoesNotExist($this->dir . '/public/_cache/example.test/search', 'never built as a file');
        $this->assertStringContainsString('href="/en/search?q=%D1%8D', $r->body, 'the language links keep the query');
        $empty = $this->get('/en/search');
        $this->assertSame(200, $empty->status);
        $this->assertStringNotContainsString('data-found', $empty->body);
        $this->assertSame(301, $this->get('/search/', 'q=x')->status);
        $xss = $this->get('/search', 'q=' . rawurlencode('<script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script>alert(1)', $xss->body);
    }

    public function testPagesNameTheSearchAndBrowsersCanAddIt(): void
    {
        $this->fixture();
        $home = $this->get('/extradition');
        $this->assertStringContainsString('<link rel="search" type="application/opensearchdescription+xml" href="/opensearch.xml"', $home->body);
        $os = $this->get('/opensearch.xml');
        $this->assertSame('application/opensearchdescription+xml', explode(';', $os->headers['Content-Type'])[0]);
        $this->assertStringContainsString('template="https://example.test/search?q={searchTerms}"', $os->body);
    }

    public function testAgentsSearchAndReadThroughTheProtocol(): void
    {
        $this->fixture();
        $init = json_decode($this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]])->body, true);
        $this->assertSame('2025-06-18', $init['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $init['result']['capabilities']);
        $this->assertSame(202, $this->mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->status);
        $tools = json_decode($this->mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->body, true);
        $this->assertSame(['search_site', 'read_page'], array_column($tools['result']['tools'], 'name'));
        $found = json_decode($this->mcp(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
            'params' => ['name' => 'search_site', 'arguments' => ['query' => 'экстрадиция', 'limit' => 1]]])->body, true)['result'];
        $this->assertSame(2, $found['structuredContent']['total']);
        $this->assertSame('https://example.test/extradition', $found['structuredContent']['results'][0]['url']);
        $this->assertStringNotContainsString('<mark>', $found['structuredContent']['results'][0]['passage']);
        $read = json_decode($this->mcp(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call',
            'params' => ['name' => 'read_page', 'arguments' => ['url' => 'https://example.test/interpol']]])->body, true)['result'];
        $this->assertStringContainsString('Красное уведомление', $read['structuredContent']['text']);
        $other = json_decode($this->mcp(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call',
            'params' => ['name' => 'read_page', 'arguments' => ['url' => 'https://elsewhere.test/interpol']]])->body, true)['result'];
        $this->assertTrue($other['isError']);
        $unknown = json_decode($this->mcp(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/list'])->body, true);
        $this->assertSame(-32601, $unknown['error']['code']);
        $this->assertSame(405, $this->k->handle(new Request('GET', 'example.test', '/_ramonak/mcp', ''))->status);
    }

    public function testWordsAndStems(): void
    {
        $this->assertSame(Belarusian::stem('экстрадыцыя'), Belarusian::stem('экстрадыцыі'));
        $this->assertSame(Belarusian::stem('вышук'), Belarusian::stem('вышуку'));
        $this->assertSame(Text::stem('экстрадиция', 'ru'), Text::stem('экстрадиции', 'ru'));
        // the stems Snowball gives for Russian
        foreach (['экстрадиция' => 'экстрадиц', 'розыска' => 'розыск', 'международного' => 'международн', 'адвокатское' => 'адвокатск',
            'уведомление' => 'уведомлен', 'интерполу' => 'интерпол', 'защититься' => 'защит', 'бывшего' => 'бывш', 'красивейший' => 'красив',
            'нравственность' => 'нравствен', 'задержанный' => 'задержа', 'ёлки' => 'елк'] as $word => $stem) {
            $this->assertSame($stem, Russian::stem($word), $word);
        }
        foreach (['extraditions' => 'extradition', 'detained' => 'detain', 'running' => 'run', 'companies' => 'compani', 'asylum' => 'asylum',
            'notices' => 'notice', 'agreed' => 'agree'] as $word => $stem) {
            $this->assertSame($stem, English::stem($word), $word);
        }
        $this->assertSame(Text::stem('extradition', 'ru'), Text::stem('extraditions', 'en'), 'a Latin word by English rules on any page');
        $this->assertSame(['ее', 'елка', '2026'], Text::words('Её ёлка 2026'));
        $text = Text::ofFields(['title' => 'T', 'body' => '<p>One&nbsp;two</p><p>three</p>', 'source_url' => 'https://x.test/', 'date' => '2026-01-01', 'author' => 'Anna'],
            ['body' => ['type' => 'html'], 'source_url' => ['type' => 'text', 'translate' => false], 'date' => ['type' => 'date'], 'author' => ['type' => 'text']]);
        $this->assertSame(['title' => 'T', 'body' => "One two\nthree\nAnna"], $text);
        $echo = Text::ofFields(['title' => 'Проверка красного уведомления', 'crumb' => 'Проверка', 'menu' => 'Проверка красного уведомления',
            'seo_title' => 'Проверка красного уведомления Интерпола | Бюро', 'lead' => 'Проверим, есть ли уведомление.'],
            ['crumb' => ['type' => 'text'], 'menu' => ['type' => 'text'], 'seo_title' => ['type' => 'text'], 'lead' => ['type' => 'text']]);
        $this->assertSame('Проверим, есть ли уведомление.', $echo['body'], 'fields that only say the title again are left out');
        $lead = Text::ofFields(['title' => 'Статус беженца', 'lead' => 'Статус беженца и защита в Литве.'], ['lead' => ['type' => 'text']]);
        $this->assertSame('Статус беженца и защита в Литве.', $lead['body'], 'a text that only begins with the title is kept');
    }

    /** A kernel whose search has a model of meaning: a few words share a sense, any other word is a sense of its own. */
    private function withMeaning(array $limits = []): Kernel
    {
        $model = new class implements Embedder {
            public int $asked = 0;
            private const SENSES = ['экстрадиц' => 0, 'выдач' => 0, 'убежищ' => 1, 'беженц' => 1, 'беженец' => 1, 'интерпол' => 2, 'розыск' => 2];
            public function model(): string
            {
                return 'test';
            }
            public function embed(array $texts, int $timeout = 30): array
            {
                $this->asked += count($texts);
                return array_map(function (string $t): array {
                    $v = array_fill(0, 32, 0.0);
                    foreach (Text::terms($t, 'ru') as $stem) {
                        $v[self::SENSES[$stem] ?? 3 + crc32($stem) % 29] += 1.0;
                    }
                    return $v;
                }, $texts);
            }
        };
        $this->model = $model;
        $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache', 'experimental' => false,
            'search_embeddings' => ['limits' => $limits + ['min_similarity' => 0.3]]]), null, null, $model);
        $this->k = $k;
        return $k;
    }

    private object $model;

    public function testMeaningFindsWhatTheWordsMiss(): void
    {
        $this->fixture();
        $this->page('asylum', '/asylum', ['title' => 'Статус беженца', 'body' => '<p>Статус беженца и защита в Литве.</p>']);
        $this->k->search->sync();
        $this->assertSame(0, $this->k->search->search($this->site, 'ru', 'убежище')['total'], 'no word of the page is in the query');
        $k = $this->withMeaning();
        $this->assertSame(['embedded' => 3, 'passages' => 3], $k->search->meaning->embed());
        $this->assertSame(['embedded' => 0, 'passages' => 0], $k->search->meaning->embed(), 'nothing changed, nothing asked');
        $found = $k->search->search($this->site, 'ru', 'убежище', 1, 10, 'a');
        $this->assertSame(['/asylum'], array_column($found['results'], 'path'));
        $this->assertStringContainsString('Литве', $found['results'][0]['snippet'], 'the passage nearest in meaning');
        $this->assertStringNotContainsString('Статус беженца.', $found['results'][0]['snippet'], 'without its title');
        $both = $k->search->search($this->site, 'ru', 'экстрадиция', 1, 10, 'a');
        $this->assertSame('/extradition', $both['results'][0]['path'], 'found by words and by meaning, it leads');
        $asked = $this->model->asked;
        $k->search->search($this->site, 'ru', '  Убежище ', 1, 10, 'a');
        $this->assertSame($asked, $this->model->asked, 'a query asked before is not asked of the model again');
    }

    public function testMeaningFollowsTheTextAndKeepsToItsLimits(): void
    {
        $this->fixture();
        $this->page('asylum', '/asylum', ['title' => 'Статус беженца', 'body' => '<p>Статус беженца.</p>']);
        $k = $this->withMeaning(['per_minute' => 1]);
        $k->search->sync();
        $k->search->meaning->embed();
        $this->assertSame(1, $k->search->search($this->site, 'ru', 'убежище', 1, 10, 'b')['total'], 'the first query of the minute asks the model');
        $this->assertSame(0, $k->search->search($this->site, 'ru', 'беженец', 1, 10, 'b')['total'], 'the second is left to the words, which miss');
        $this->assertSame(1, $k->search->search($this->site, 'ru', 'беженец', 1, 10, 'c')['total'], 'another address has its own minute');
        $this->assertSame(1, $k->search->search($this->site, 'ru', 'убежище', 1, 10, 'b')['total'], 'a kept query needs no asking');
        $this->op('content.save', ['item' => 'asylum', 'lang' => 'ru', 'fields' => ['title' => 'Помощь', 'body' => '<p>Помощь в Литве.</p>'], 'publish' => true]);
        $k->search->sync();
        $this->assertSame(0, (int) $k->db->value("SELECT COUNT(*) FROM search_chunk c JOIN search_doc d ON d.id = c.doc_id WHERE d.path = '/asylum'"), 'old passages go with the old text');
        $this->assertSame(1, $k->search->meaning->embed()['embedded']);
        $this->assertSame(0, $k->search->search($this->site, 'ru', 'убежище', 1, 10, 'b')['total'], 'the new text has nothing of it');
        $this->op('publication.unpublish', ['item' => 'asylum', 'lang' => 'ru']);
        $k->search->sync();
        $this->assertSame(0, (int) $k->db->value('SELECT COUNT(*) FROM search_chunk WHERE doc_id NOT IN (SELECT id FROM search_doc)'));
    }

    public function testPassagesKeepTheirTitleAndSize(): void
    {
        $long = str_repeat('Первое предложение довольно длинного абзаца. ', 40);
        $passages = Meaning::passages('Заголовок', "Короткий абзац.\n" . $long);
        $this->assertGreaterThan(2, count($passages));
        foreach ($passages as $p) {
            $this->assertStringStartsWith("Заголовок.\n", $p);
            $this->assertLessThanOrEqual(Meaning::PASSAGE + 20, mb_strlen($p));
        }
        $this->assertSame(['Заголовок'], Meaning::passages('Заголовок', ''));
    }
}
