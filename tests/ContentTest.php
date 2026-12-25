<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Kernel;
use Ramonak\Operation\Actor;
use Ramonak\OperationError;

// guards: src/Operation/Operations.php
final class ContentTest extends TestCase
{
    private string $dir;
    private Kernel $k;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-content-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
        $this->k = new Kernel(new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'], 'var_dir' => $this->dir . '/var',
            'sites_dir' => dirname(__DIR__) . '/examples/sites', 'cache_dir' => $this->dir . '/public/_cache']));
        $this->k->migrate();
        $this->k->sites->sync('example');
        $this->run_('content.create', ['item' => 'n', 'kind' => 'news', 'lang' => 'ru', 'path' => '/news/n']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function run_(string $operation, array $input): array
    {
        return $this->k->operations->run($this->k->sites->byKey('example'), new Actor('m-1', 'trusted', 'test'), $operation, $input);
    }

    private function save(string $lang, array $fields, array $more = []): array
    {
        return $this->run_('content.save', ['item' => 'n', 'lang' => $lang, 'fields' => $fields] + $more);
    }

    private function latest(string $lang): array
    {
        return $this->run_('content.read', ['item' => 'n'])['languages'][$lang]['latest']['fields'];
    }

    #[TestDox('content.save with merge keeps a field not given')]
    public function testMergeKeepsAFieldNotGiven(): void
    {
        $all = ['title' => 'Новость', 'date' => '2026-11-01', 'body' => '<p>Текст</p>'];
        $this->save('ru', $all);
        $this->save('ru', ['title' => 'Другая'], ['merge' => true]);
        $this->assertEquals(['title' => 'Другая'] + $all, $this->latest('ru'));

        $this->save('ru', ['body' => null], ['merge' => true]);
        $this->assertEquals(['title' => 'Другая', 'date' => '2026-11-01'], $this->latest('ru'), 'a field given as null goes');

        $this->save('ru', ['title' => 'Одна', 'date' => '2026-11-02']);
        $this->save('ru', $all);
        $this->save('ru', ['title' => 'Без флага', 'date' => '2026-11-02']);
        $this->assertArrayNotHasKey('body', $this->latest('ru'), 'without merge the version is what is given');
    }

    public function testMergeTakesNothingFromAnotherLanguage(): void
    {
        $this->save('ru', ['title' => 'Новость', 'date' => '2026-11-01', 'body' => '<p>Текст</p>']);
        try {
            $this->save('en', ['body' => '<p>Text</p>'], ['merge' => true]);
            $this->fail('a required field was taken from another language');
        } catch (OperationError $e) {
            $this->assertSame('field_required', $e->error);
        }
    }

    public function testMergeIsTrueOrFalse(): void
    {
        $this->expectExceptionMessage('merge is true or false');
        $this->save('ru', ['title' => 'Новость', 'date' => '2026-11-01'], ['merge' => 'yes']);
    }
}
