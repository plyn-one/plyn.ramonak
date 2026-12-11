<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Kernel;
use Ramonak\OperationError;
use Ramonak\PublicResources;
use Ramonak\Http\Request;
use Ramonak\Site;
use Ramonak\Storage;

final class PublicResourcesTest extends TestCase
{
    private string $dir;
    private Kernel $kernel;
    private Site $site;
    private PublicResources $resources;
    private int $now = 1800000000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ramonak-resources-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/var', 0700, true);
        mkdir($this->dir . '/public/assets/ref', 0755, true);
        $cfg = new Config(['database' => ['dsn' => 'sqlite:' . $this->dir . '/db.sqlite'],
            'var_dir' => $this->dir . '/var', 'sites_dir' => dirname(__DIR__) . '/examples/sites',
            'cache_dir' => $this->dir . '/public/_cache', 'public_dir' => $this->dir . '/public',
            'site_asset_roots' => ['example' => 'assets'], 'experimental' => false]);
        $this->kernel = new Kernel($cfg);
        $this->kernel->migrate();
        $this->site = $this->kernel->sites->sync('example');
        $this->resources = new PublicResources($this->kernel->db, $cfg, fn () => $this->now);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function item(string $path, string $bytes, string $mode = 'compat'): array
    {
        file_put_contents($this->dir . '/public' . $path, $bytes);
        return ['path' => $path, 'sha256' => hash('sha256', $bytes), 'mode' => $mode];
    }

    public function testArchiveDeduplicatesAndKeepsActiveAndBoundedUrlsWithExactRollback(): void
    {
        $a = $this->item('/assets/old.js', 'old data');
        $b = $this->item('/assets/ref/copy.js', 'old data');
        $c = $this->item('/assets/bottom.html', '<footer>Still used</footer>', 'active');
        $plan = [$a, $b, $c];
        self::assertSame(3, $this->resources->adopt($this->site, $plan)['adopted']);
        self::assertSame(3, $this->resources->adopt($this->site, $plan)['adopted']);
        self::assertSame(2, $this->resources->status($this->site)['unique_blobs']);
        self::assertNull($this->resources->serve($this->site, $a['path']));
        self::assertFalse($this->resources->needsEngine());
        self::assertSame(3, $this->resources->detach($this->site, $plan)['detached']);
        self::assertTrue($this->resources->needsEngine());
        self::assertFileDoesNotExist($this->dir . '/public' . $a['path']);
        self::assertSame('old data', $this->resources->serve($this->site, $a['path'])->body);
        self::assertSame('<footer>Still used</footer>', $this->resources->serve($this->site, $c['path'])->body);
        self::assertSame('no-store', $this->resources->serve($this->site, $a['path'])->headers['Cache-Control']);
        self::assertNull($this->resources->serve($this->site, '/assets/OLD.js'));
        self::assertNull($this->resources->serve($this->site, '/assets/unregistered.js'));
        self::assertSame(3, $this->resources->detach($this->site, $plan)['already_detached']);
        $this->now += PublicResources::COMPAT_SECONDS;
        self::assertSame(410, $this->resources->serve($this->site, $a['path'])->status);
        self::assertSame(200, $this->resources->serve($this->site, $c['path'])->status);
        $export = $this->resources->export($this->site, [$a], new Storage($this->dir . '/var', $this->dir));
        self::assertSame('old data', file_get_contents($export['path'] . '/old.js'));
        self::assertSame(3, $this->resources->restore($this->site, $plan)['restored']);
        self::assertFalse($this->resources->needsEngine());
        self::assertSame('old data', file_get_contents($this->dir . '/public' . $b['path']));
        self::assertNull($this->resources->serve($this->site, $a['path']));
    }

    public function testDriftRefusedBeforeAnyRemovalAndUnsafePathsRefused(): void
    {
        $a = $this->item('/assets/one.js', 'one');
        $b = $this->item('/assets/two.js', 'two');
        $this->resources->adopt($this->site, [$a, $b]);
        file_put_contents($this->dir . '/public' . $b['path'], 'changed');
        try {
            $this->resources->detach($this->site, [$a, $b]);
            self::fail('drift removed');
        } catch (OperationError $e) {
            self::assertSame('resource_drift', $e->error);
        }
        self::assertFileExists($this->dir . '/public' . $a['path']);
        self::assertFalse($this->resources->needsEngine());
        foreach (['/assets/../outside.js', '/assets/.hidden.js', '/other/one.js', '/assets/run.php'] as $path) {
            try {
                $this->resources->adopt($this->site, [['path' => $path, 'sha256' => $a['sha256'], 'mode' => 'compat']]);
                self::fail('bad path adopted');
            } catch (OperationError $e) {
                self::assertSame('resource_path', $e->error);
            }
        }
        symlink($this->dir . '/public/assets/one.js', $this->dir . '/public/assets/link.js');
        try {
            $this->resources->adopt($this->site, [['path' => '/assets/link.js', 'sha256' => $a['sha256'], 'mode' => 'compat']]);
            self::fail('link adopted');
        } catch (OperationError $e) {
            self::assertSame('resource_path', $e->error);
        }
    }

    public function testKernelOnlyServesRegisteredDetachedResourcesOnReadRequests(): void
    {
        $item = $this->item('/assets/footer.html', '<footer>approved</footer>', 'active');
        $this->resources->adopt($this->site, [$item]);
        $this->resources->detach($this->site, [$item]);
        $r = $this->kernel->handle(new Request('GET', 'example.test', $item['path'], ''));
        self::assertSame(200, $r->status);
        self::assertSame('<footer>approved</footer>', $r->body);
        self::assertSame('text/html; charset=utf-8', $r->headers['Content-Type']);
        self::assertSame('noindex, nofollow', $r->headers['X-Robots-Tag']);
        self::assertSame(405, $this->kernel->handle(new Request('POST', 'example.test', $item['path'], ''))->status);
        self::assertSame(404, $this->kernel->handle(new Request('GET', 'other.test', $item['path'], ''))->status);
    }
}
