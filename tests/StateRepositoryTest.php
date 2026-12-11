<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\State\DirectoryStore;
use Ramonak\State\ObjectStore;
use Ramonak\State\Repository;

final class StateRepositoryTest extends TestCase
{
    private string $root;
    private string $key;
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ramonak-state-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->key = random_bytes(32);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') as $path) unlink($path);
        foreach (glob($this->root . '/.pending-*') as $path) unlink($path);
        rmdir($this->root);
    }

    public function testFullChangedAndUnchangedStateRequestCounts(): void
    {
        $a = random_bytes(Repository::BLOCK);
        $b = random_bytes(Repository::BLOCK);
        $c = random_bytes(Repository::BLOCK);
        $original = ['db/main' => $a . $b, 'media/a' => $a, 'empty' => ''];
        $changed = ['db/main' => $a . $c, 'media/a' => $a, 'empty' => ''];
        $store = new DirectoryStore($this->root);
        $r = new Repository($store, $this->key);
        $one = $r->save($original);
        self::assertSame(2, $one['new_blocks']);
        self::assertSame(1, $one['reused_blocks']);
        self::assertSame(0, $store->counters()['gets']);
        self::assertSame(2, $store->counters()['puts']);

        $store = new DirectoryStore($this->root);
        $two = (new Repository($store, $this->key))->save($changed, $one['state']);
        self::assertSame(1, $two['new_blocks']);
        self::assertSame(2, $two['reused_blocks']);
        self::assertSame(Repository::BLOCK, $two['new_block_bytes']);
        self::assertSame(1, $store->counters()['gets']);
        self::assertSame(2, $store->counters()['puts']);

        $store = new DirectoryStore($this->root);
        $three = (new Repository($store, $this->key))->save($changed, $two['state']);
        self::assertTrue($three['unchanged']);
        self::assertSame($two['state'], $three['state']);
        self::assertSame(1, $store->counters()['gets']);
        self::assertSame(0, $store->counters()['puts']);

        // Restore needs only the new manifest and referenced packs, not the old manifest.
        $store = new DirectoryStore($this->root);
        $r = new Repository($store, $this->key);
        $expected = $original; ksort($expected);
        self::assertSame($expected, $r->restore($one['state']));
        unlink($this->root . '/state-' . $one['state']);
        $store = new DirectoryStore($this->root);
        $expected = $changed; ksort($expected);
        self::assertSame($expected, (new Repository($store, $this->key))->restore($two['state']));
        self::assertSame(3, $store->counters()['gets']);
        self::assertSame(0, $store->counters()['puts']);
    }

    public function testManyBlocksArePackedAndReadOnce(): void
    {
        $entries = [];
        for ($i = 0; $i < 20; $i++) $entries['data/' . sprintf('%02d', $i)] = random_bytes(Repository::BLOCK);
        $store = new DirectoryStore($this->root);
        $id = (new Repository($store, $this->key))->save($entries);
        self::assertSame(20, $id['new_blocks']);
        self::assertSame(2, $id['new_packs']);
        self::assertSame(3, $store->counters()['puts']);
        $store = new DirectoryStore($this->root);
        self::assertSame($entries, (new Repository($store, $this->key))->restore($id['state']));
        self::assertSame(3, $store->counters()['gets']);
    }

    public function testWrongKeyAndDamagedPackAreRefused(): void
    {
        $store = new DirectoryStore($this->root);
        $r = new Repository($store, $this->key);
        $saved = $r->save(['a' => 'private fixture']);
        try {
            (new Repository($store, random_bytes(32)))->restore($saved['state']);
            self::fail('Wrong key accepted');
        } catch (\RuntimeException $e) { self::assertSame('Object authentication failed', $e->getMessage()); }
        $packs = glob($this->root . '/pack-*');
        self::assertCount(1, $packs);
        $bytes = file_get_contents($packs[0]);
        $bytes[30] = chr(ord($bytes[30]) ^ 1);
        file_put_contents($packs[0], $bytes);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Object identity mismatch');
        $r->restore($saved['state']);
    }

    public function testMissingPackIsRefused(): void
    {
        $r = new Repository(new DirectoryStore($this->root), $this->key);
        $saved = $r->save(['a' => 'fixture']);
        unlink(glob($this->root . '/pack-*')[0]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing or oversized object');
        $r->restore($saved['state']);
    }

    public function testInterruptedPublicationPreservesPreviousState(): void
    {
        $store = new DirectoryStore($this->root);
        $r = new Repository($store, $this->key);
        $old = $r->save(['a' => 'old']);
        $failing = new class($store) implements ObjectStore {
            public function __construct(private ObjectStore $store) {}
            public function put(string $name, string $bytes): void {
                if (str_starts_with($name, 'state-')) throw new \RuntimeException('Simulated interruption');
                $this->store->put($name, $bytes);
            }
            public function get(string $name): string { return $this->store->get($name); }
        };
        try {
            (new Repository($failing, $this->key))->save(['a' => 'new'], $old['state']);
            self::fail('Interrupted publication accepted');
        } catch (\RuntimeException $e) { self::assertSame('Simulated interruption', $e->getMessage()); }
        self::assertCount(1, glob($this->root . '/state-*'));
        self::assertSame(['a' => 'old'], $r->restore($old['state']));
    }

    public function testInvalidLogicalNameRejectedBeforeWrite(): void
    {
        $store = new DirectoryStore($this->root);
        try {
            (new Repository($store, $this->key))->save(['../escape' => 'fixture']);
            self::fail('Traversal accepted');
        } catch (\InvalidArgumentException $e) { self::assertSame('Invalid logical entry', $e->getMessage()); }
        self::assertSame(0, $store->counters()['puts']);
    }

    public function testRemovalDoesNotRequireOldManifestOrDataReads(): void
    {
        $r = new Repository(new DirectoryStore($this->root), $this->key);
        $one = $r->save(['a' => 'keep', 'b' => 'remove']);
        $store = new DirectoryStore($this->root);
        $two = (new Repository($store, $this->key))->save(['a' => 'keep'], $one['state']);
        self::assertSame(0, $two['new_blocks']);
        self::assertSame(1, $store->counters()['gets']);
        self::assertSame(1, $store->counters()['puts']);
        self::assertSame(['a' => 'keep'], $r->restore($two['state']));
        self::assertSame(['a' => 'keep', 'b' => 'remove'], $r->restore($one['state']));
    }
}
