<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Db;
use Ramonak\Migrator;
use Ramonak\Render\PageCache;

/** Built pages against the removals that race them (plyn-one/plyn.laba#1494): no stale page outlives a change. */
final class PageCacheTest extends TestCase
{
    private string $dir;
    private Db $db;
    private PageCache $cache;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-pagecache-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->db = new Db('sqlite:' . $this->dir . '/db.sqlite');
        (new Migrator($this->db, dirname(__DIR__) . '/migrations'))->migrate();
        $this->cache = new PageCache($this->db, $this->dir . '/_cache');
        $this->db->insert('INSERT INTO site (id, site_key, default_language, indexable, settings) VALUES (1, ?, ?, 1, ?)', ['example', 'ru', '{}']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function built(string $path): bool
    {
        return is_file($this->cache->file('example.test', $path));
    }

    public function testAPageRenderedBeforeARemovalIsNotPublished(): void
    {
        $since = $this->cache->generation();
        // the page is being rendered from the old item when the item changes: nothing is built yet, so nothing is found
        $this->assertSame(0, $this->cache->invalidate(['item:1']));
        $this->assertFalse($this->cache->store(1, 'example.test', '/a', 'old', ['item:1'], $since));
        $this->assertFalse($this->built('/a'), 'the stale page is not left for the web server');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM built_page'), 'nor recorded');

        $this->assertTrue($this->cache->store(1, 'example.test', '/a', 'new', ['item:1'], $this->cache->generation()));
        $this->assertSame('new', file_get_contents($this->cache->file('example.test', '/a')));
        $this->assertSame(1, $this->cache->invalidate(['item:1']));
        $this->assertFalse($this->built('/a'));
    }

    public function testAPageStoredWhileAChangeIsUncommittedIsRemovedWhenItCommits(): void
    {
        $this->db->tx(function (): void {
            $this->cache->invalidate(['item:1']);
            // another request renders the content as it was before the commit and stores it before the commit
            $this->assertTrue($this->cache->store(1, 'example.test', '/a', 'old', ['item:1'], $this->cache->generation()));
        });
        $this->assertFalse($this->built('/a'), 'the removal is made again once the change is committed');
    }

    public function testAPurgeAlsoStopsAPageRenderedBeforeIt(): void
    {
        $since = $this->cache->generation();
        $this->cache->purgeSite(1);
        $this->assertFalse($this->cache->store(1, 'example.test', '/b', 'old', ['item:2'], $since));
        $since = $this->cache->generation();
        $this->cache->purgePath('example.test', '/c');
        $this->assertFalse($this->cache->store(1, 'example.test', '/b', 'old', ['item:2'], $since));
    }

    public function testARefusedRecordIsNoError(): void
    {
        // the database refuses to record the page, as in a deadlock of two requests building it at once
        $this->db->exec('DROP TABLE built_page_dep');
        $this->assertFalse($this->cache->store(1, 'example.test', '/d', 'page', ['item:3'], $this->cache->generation()));
        $this->assertFalse($this->built('/d'));
        $this->assertSame([], glob($this->dir . '/_cache/example.test/d/.index.*'), 'no temporary file is left');
    }
}
