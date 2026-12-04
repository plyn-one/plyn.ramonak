<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\OperationError;
use Ramonak\Release;

/** A release of the engine: one at a time, switched at once, back by itself when a site does not answer, rolled back. */
final class ReleaseTest extends TestCase
{
    private string $base;
    private string $root;
    /** @var array<string,string> the sites that do not answer once the new release runs */
    private array $failing = [];
    /** @var array<string,string> the sites that do not answer whatever runs */
    private array $broken = [];
    /** @var list<string> */
    private array $ran = [];
    private int $migrateCode = 0;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/ramonak-release-' . bin2hex(random_bytes(4));
        $this->root = $this->base . '/html';
        mkdir($this->root, 0777, true);
        file_put_contents($this->root . '/.htaccess', "old rules\n");
        $this->tree($this->base . '/releases/aaaaaaaaaaaa', 'aaaa');
        symlink('releases/aaaaaaaaaaaa', $this->base . '/current');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    private function tree(string $dir, string $rules): void
    {
        mkdir($dir . '/bin', 0777, true);
        mkdir($dir . '/public', 0777, true);
        mkdir($dir . '/tests', 0777, true);
        file_put_contents($dir . '/bin/ramonak', '');
        file_put_contents($dir . '/rules', $rules . "\n");
    }

    private function release(int $keep = 5): Release
    {
        return new Release($this->base, $this->root,
            fetch: function (string $commit, string $into): void {
                $this->tree($into, substr($commit, 0, 4));
            },
            vendor: function (string $release, ?string $from): void {
                mkdir($release . '/vendor');
                file_put_contents($release . '/vendor/from', (string) $from);
            },
            run: function (string $release, array $args): int {
                $this->ran[] = basename($release) . ' ' . implode(' ', $args);
                if ($args === ['migrate']) {
                    return $this->migrateCode;
                }
                if ($args === ['htaccess']) {
                    copy($release . '/rules', $release . '/public/.htaccess');
                }
                return 0;
            },
            probe: fn (): array => $this->broken + ($this->current() === 'aaaaaaaaaaaa' ? [] : $this->failing),
            keep: $keep);
    }

    private function current(): string
    {
        return basename((string) readlink($this->base . '/current'));
    }

    public function testAReleaseIsBuiltBesideTheRunningOneAndSwitchedTo(): void
    {
        $result = $this->release()->release(str_repeat('b', 40), 'test');
        $this->assertSame('bbbbbbbbbbbb', $this->current());
        $dir = $this->base . '/releases/bbbbbbbbbbbb';
        $this->assertSame(str_repeat('b', 40) . "\n", file_get_contents($dir . '/RELEASE'));
        $this->assertDirectoryDoesNotExist($dir . '/tests');
        $this->assertSame($this->base . '/releases/aaaaaaaaaaaa', file_get_contents($dir . '/vendor/from'), 'vendor/ is offered from the running release');
        $this->assertSame(['bbbbbbbbbbbb migrate', 'bbbbbbbbbbbb htaccess', 'bbbbbbbbbbbb cache:purge'], $this->ran);
        $this->assertSame("bbbb\n", file_get_contents($this->root . '/.htaccess'));
        $this->assertSame("old rules\n", file_get_contents((string) $result['htaccess_saved']), 'the old .htaccess is kept');
        $this->assertSame('released', json_decode((string) file_get_contents($this->base . '/var/releases.log'), true)['result']);
        $this->assertSame(['release' => 'bbbbbbbbbbbb', 'unchanged' => true], $this->release()->release(str_repeat('b', 40), 'test'));
    }

    public function testASecondReleaseWhileOneRunsIsRefusedNamingTheHolder(): void
    {
        mkdir($this->base . '/var');
        $h = fopen($this->base . '/var/release.lock', 'c+');
        flock($h, LOCK_EX);
        fwrite($h, json_encode(['what' => str_repeat('c', 40), 'by' => 'another session', 'since' => '2026-12-04T09:00:00+00:00']));
        fflush($h);
        try {
            $this->release()->release(str_repeat('b', 40), 'test');
            $this->fail('a second release ran');
        } catch (OperationError $e) {
            $this->assertSame('release_running', $e->error);
            $this->assertStringContainsString('another session', $e->getMessage());
        }
        $this->assertSame('aaaaaaaaaaaa', $this->current(), 'nothing changed');
        $this->assertSame('another session', $this->release()->status()['running']['by']);
        flock($h, LOCK_UN);
        fclose($h);
        $this->assertNull($this->release()->status()['running']);
    }

    public function testAReleaseWhoseSitesDoNotAnswerGoesBackByItself(): void
    {
        $this->failing = ['michalevic.org' => '500'];
        try {
            $this->release()->release(str_repeat('b', 40), 'test');
            $this->fail('a failing release stayed');
        } catch (OperationError $e) {
            $this->assertSame('release_failing', $e->error);
        }
        $this->assertSame('aaaaaaaaaaaa', $this->current());
        $this->assertSame("old rules\n", file_get_contents($this->root . '/.htaccess'), 'the old .htaccess is back');
    }

    public function testASiteThatDidNotAnswerBeforeHoldsNoRelease(): void
    {
        $this->broken = ['lapsed.example' => '000'];
        $result = $this->release()->release(str_repeat('b', 40), 'test');
        $this->assertSame('bbbbbbbbbbbb', $this->current());
        $this->assertSame(['lapsed.example' => '000'], $result['not_answering_before']);
    }

    public function testAFailedMigrationSwitchesNothing(): void
    {
        $this->migrateCode = 1;
        try {
            $this->release()->release(str_repeat('b', 40), 'test');
            $this->fail('released past a failed migration');
        } catch (OperationError $e) {
            $this->assertSame('release_migration', $e->error);
        }
        $this->assertSame('aaaaaaaaaaaa', $this->current());
        $this->assertSame("old rules\n", file_get_contents($this->root . '/.htaccess'));
    }

    public function testRollbackReturnsToThePreviousRelease(): void
    {
        $this->release()->release(str_repeat('b', 40), 'test');
        $this->release()->release(str_repeat('c', 40), 'test');
        $this->assertSame('bbbbbbbbbbbb', $this->release()->rollback('test')['release']);
        $this->assertSame('bbbbbbbbbbbb', $this->current());
    }

    public function testOnlyTheLastReleasesAreKeptWithTheRunningAndThePrevious(): void
    {
        // the order of releases is the order they were made in
        $then = time() - 100;
        touch($this->base . '/releases/aaaaaaaaaaaa', $then);
        foreach (['b', 'c', 'd', 'e'] as $i => $c) {
            $this->release(keep: 2)->release(str_repeat($c, 40), 'test');
            touch($this->base . '/releases/' . str_repeat($c, 12), $then + $i + 1);
        }
        $left = array_map('basename', glob($this->base . '/releases/*'));
        sort($left);
        $this->assertSame([str_repeat('d', 12), str_repeat('e', 12)], $left);
    }
}
