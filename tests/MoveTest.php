<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Http\Request;
use Ramonak\Kernel;
use Ramonak\Move;
use Ramonak\Operation\Actor;
use Ramonak\OperationError;

/** An installation with the example site carried into an empty one with other paths, and back. */
final class MoveTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-move-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function installation(string $name): Kernel
    {
        $base = $this->dir . '/' . $name;
        foreach (['var', 'sites', 'public'] as $folder) {
            mkdir($base . '/' . $folder, 0755, true);
        }
        $k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $base . '/db.sqlite'], 'var_dir' => $base . '/var', 'sites_dir' => $base . '/sites',
            'cache_dir' => $base . '/public/_cache', 'media_dir' => $base . '/public/media', 'experimental' => false,
            'bridge' => ['example' => str_repeat('k', 40)]] + ($name === 'old' ? ['mail' => ['from' => 'a@example.test']] : [])));
        $k->migrate();
        return $k;
    }

    private function filled(): Kernel
    {
        $k = $this->installation('old');
        exec('cp -r ' . escapeshellarg(dirname(__DIR__) . '/examples/sites/example') . ' ' . escapeshellarg($this->dir . '/old/sites/example'));
        mkdir($this->dir . '/old/public/assets/css', 0755, true);
        file_put_contents($this->dir . '/old/public/assets/css/site.css', 'main { color: red }');
        $site = $k->sites->sync('example');
        $op = fn (string $name, array $input) => $k->operations->run($site, new Actor('m-1', 'trusted', 'claude'), $name, $input);
        // a page under another, so that a row names one of its own table
        $op('content.create', ['item' => 'home', 'kind' => 'home', 'lang' => 'ru', 'path' => '/']);
        $op('content.save', ['item' => 'home', 'lang' => 'ru', 'fields' => ['title' => 'Главная', 'body' => '<p>Ёлка “и” 🎄</p>'], 'publish' => true]);
        $op('content.create', ['item' => 'n', 'kind' => 'news', 'lang' => 'ru', 'path' => '/news/n', 'parent' => 'home']);
        $op('content.save', ['item' => 'n', 'lang' => 'ru', 'fields' => ['title' => 'Новость первая', 'body' => '<p>один</p>'], 'publish' => true]);
        $op('content.save', ['item' => 'n', 'lang' => 'ru', 'fields' => ['title' => 'Новость вторая', 'body' => '<p>два</p>'], 'publish' => true]);
        $op('route.set', ['item' => 'n', 'lang' => 'ru', 'path' => '/news/moved']);
        $op('media.add', ['data_base64' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><path d="M0 0h9v9z"/></svg>')]);
        $k->handle(new Request('POST', 'example.test', '/_ramonak/form/contact', '', ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.test'],
            http_build_query(['name' => 'Проба', 'contact' => 'a@example.test', 'message' => "две\nстроки", 'consent' => '1'])));
        $k->search->sync();
        return $k;
    }

    private function move(Kernel $k): Move
    {
        return new Move($k, dirname(__DIR__) . '/migrations');
    }

    private function package(string $name): string
    {
        $dir = $this->dir . '/' . $name;
        mkdir($dir, 0700, true);
        return $dir;
    }

    private function refused(string $error, callable $work): void
    {
        try {
            $work();
            $this->fail("not refused: {$error}");
        } catch (OperationError $e) {
            $this->assertSame($error, $e->error);
        }
    }

    public function testEveryAddressAnswersTheSameAfterAMoveAndTheWayBack(): void
    {
        $old = $this->filled();
        $before = $this->move($old)->answers($old->sites->byKey('example'));
        $this->assertSame(200, $before['/news/moved']['status']);
        $this->assertSame(301, $before['/news/n']['status']);
        $exported = $this->move($old)->export($this->package('there'), ['assets']);
        $this->assertStringNotContainsString(str_repeat('k', 40), (string) file_get_contents($this->dir . '/there/manifest.json'), 'no key leaves with the package');

        $new = $this->installation('new');
        $done = $this->move($new)->import($this->dir . '/there');
        $this->assertSame($exported['rows'], $done['rows']);
        $this->assertSame(['mail'], $done['config_missing']);
        $this->assertSame([], Move::differences($before, $this->move($new)->answers($new->sites->byKey('example'))));
        $this->assertSame('main { color: red }', file_get_contents($this->dir . '/new/public/assets/css/site.css'));
        foreach (['item', 'item_version', 'publication', 'event', 'form_entry', 'media', 'job'] as $table) {
            $rows = $old->db->all("SELECT * FROM {$table} ORDER BY id");
            $this->assertNotSame([], $rows, $table);
            $this->assertSame($rows, $new->db->all("SELECT * FROM {$table} ORDER BY id"), $table);
        }
        // the history came whole: the earlier version can be published on the new host
        $new->operations->run($new->sites->byKey('example'), new Actor('m-1', 'trusted'), 'publication.rollback', ['item' => 'n', 'lang' => 'ru']);
        $changed = $this->move($new)->answers($new->sites->byKey('example'));
        $this->assertStringContainsString('Новость первая', $new->handle(new Request('GET', 'example.test', '/news/moved', ''))->body);

        // back, with what changed meanwhile, into an empty installation
        $this->move($new)->export($this->package('back'), ['assets']);
        $again = $this->installation('again');
        $this->move($again)->import($this->dir . '/back');
        $this->assertSame([], Move::differences($changed, $this->move($again)->answers($again->sites->byKey('example'))));
        $this->assertArrayHasKey('/news/moved', Move::differences($before, $changed), 'a changed page is told');
    }

    public function testAnInstallationThatHoldsASiteIsNotWrittenOver(): void
    {
        $old = $this->filled();
        $this->move($old)->export($this->package('p'));
        $this->refused('move_not_empty', fn () => $this->move($old)->import($this->dir . '/p'));
        $new = $this->installation('new');
        file_put_contents($this->dir . '/new/sites/other', 'x');
        $this->refused('move_not_empty', fn () => $this->move($new)->import($this->dir . '/p'));
        $this->assertSame('x', file_get_contents($this->dir . '/new/sites/other'));
    }

    public function testAPackageChangedOnTheWayLeavesTheNewInstallationEmpty(): void
    {
        $this->move($this->filled())->export($this->package('p'), ['assets']);
        $new = $this->installation('new');
        $rows = $this->dir . '/p/tables/item_version.jsonl';
        $kept = (string) file_get_contents($rows);
        file_put_contents($rows, str_replace('два', 'три', $kept));
        $this->refused('move_rows', fn () => $this->move($new)->import($this->dir . '/p'));
        $this->assertSame(0, (int) $new->db->value('SELECT COUNT(*) FROM site'));
        $this->assertFileDoesNotExist($this->dir . '/new/sites/example');
        $this->assertFileDoesNotExist($this->dir . '/new/public/assets');
        file_put_contents($rows, $kept);
        file_put_contents($this->dir . '/p/files/public/assets/css/site.css', 'other');
        $this->refused('move_package', fn () => $this->move($new)->import($this->dir . '/p'));
    }

    public function testWhatIsNotTheSitesOwnIsNotPacked(): void
    {
        $old = $this->filled();
        foreach (['_cache', 'index.php', '../var', 'media', '.htaccess'] as $name) {
            $dir = $this->package('p' . md5($name));
            $this->refused('move_public', fn () => $this->move($old)->export($dir, [$name]));
        }
        mkdir($this->dir . '/open', 0755);
        $this->refused('move_folder', fn () => $this->move($old)->export($this->dir . '/open'));
    }
}
