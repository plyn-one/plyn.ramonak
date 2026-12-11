<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\OperationError;
use Ramonak\Storage;

final class StorageTest extends TestCase
{
    private string $base;
    private int $now = 1800000000;
    private Storage $storage;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/ramonak-storage-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0700, true);
        mkdir($this->base . '/backups', 0700);
        $this->storage = new Storage($this->base . '/var', $this->base, fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testCompletedWorkExpiresButActiveAndLegacyFilesStay(): void
    {
        $a = $this->storage->create('work', 'journal/1', 'Test rendering');
        $b = $this->storage->create('backup', 'journal/2', 'Rollback');
        $c = $this->storage->create('migration', 'journal/3', 'Migration');
        $active = $this->storage->create('work', 'journal/4', 'Still working');
        file_put_contents($a['path'] . '/render.html', 'abc');
        file_put_contents($this->base . '/backups/old.sql', 'legacy');
        $m = $this->storage->finish($a['id']);
        $this->storage->finish($b['id']);
        $this->storage->finish($c['id']);
        $this->assertSame($this->now + 86400, $m['expires_at']);
        $this->now += 86400;
        $this->assertSame($m, $this->storage->finish($a['id']));
        $preview = $this->storage->prune();
        $this->assertSame([$a['id']], array_column($preview['eligible'], 'id'));
        $this->assertSame(3, $preview['eligible_bytes']);
        $this->assertFileExists($a['path'] . '/render.html');
        $this->assertSame([$a['id']], $this->storage->prune(false)['removed']);
        $this->assertDirectoryDoesNotExist(dirname($a['path']));
        $this->now += 6 * 86400;
        $this->assertEqualsCanonicalizing([$b['id'], $c['id']], $this->storage->prune(false)['removed']);
        $this->assertDirectoryExists($active['path']);
        $this->assertFileExists($this->base . '/backups/old.sql');
        $this->assertSame('active', $this->storage->status()['workspaces'][0]['state']);
        $this->assertTrue($this->storage->status()['workspaces'][0]['needs_review']);
        $this->assertCount(1, $this->storage->status()['unclassified']);
    }

    public function testUnknownAndLinkedPathsAreNotFollowed(): void
    {
        $a = $this->storage->create('work', 'task', 'test');
        $outside = $this->base . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/keep', 'untouched');
        symlink($outside, $a['path'] . '/link');
        $b = $this->storage->create('work', 'task', 'unexpected file');
        $this->storage->finish($a['id']);
        $this->storage->finish($b['id']);
        file_put_contents(dirname($b['path']) . '/unexpected', 'retain');
        symlink($outside, $this->base . '/var/workspaces/' . str_repeat('f', 24));
        $this->now += 86400;
        $this->assertSame([$a['id']], $this->storage->prune(false)['removed']);
        $this->assertFileExists($outside . '/keep');
        $this->assertFileExists(dirname($b['path']) . '/unexpected');
        $this->assertCount(2, $this->storage->status()['unclassified']);
    }

    public function testConcurrentLifecycleOperationIsRefused(): void
    {
        $this->storage->create('backup', 'task', 'test');
        $h = fopen($this->base . '/var/workspaces/.lock', 'c+');
        flock($h, LOCK_EX);
        try {
            $this->storage->prune(false);
            $this->fail('cleanup ran while locked');
        } catch (OperationError $e) {
            $this->assertSame('storage_busy', $e->error);
        } finally {
            fclose($h);
        }
    }

    public function testSymlinkRootIsRefused(): void
    {
        symlink($this->base . '/backups', $this->base . '/var/workspaces');
        $this->expectException(OperationError::class);
        $this->storage->prune(false);
    }
}
