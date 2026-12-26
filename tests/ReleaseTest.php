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
    private ?string $failRefreshWord = null;
    /** @var ?\Closure(): array<string,string> what does not answer, when a test of a site's files decides it */
    private ?\Closure $siteProbe = null;

    private bool $policyOfSite = false;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/ramonak-release-' . bin2hex(random_bytes(4));
        $this->root = $this->base . '/html';
        mkdir($this->root, 0777, true);
        file_put_contents($this->root . '/.htaccess', "old rules\n");
        $this->tree($this->base . '/releases/aaaaaaaaaaaa', 'aaaa');
        file_put_contents($this->base . '/releases/aaaaaaaaaaaa/RELEASE', str_repeat('a', 40) . "\n");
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

    private function release(int $keep = 5, ?int $siteKeep = null, array $assetRoots = []): Release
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
                if ($args === ['site:sync', 'demo'] && $this->failRefreshWord !== null && $this->siteWord() === $this->failRefreshWord) {
                    return 1;
                }
                if ($args === ['htaccess']) {
                    copy($release . '/rules', $release . '/public/.htaccess');
                    if ($this->policyOfSite) {
                        file_put_contents($release . '/public/.htaccess', 'policy ' . $this->siteWord() . "\n");
                    }
                }
                return 0;
            },
            probe: fn (): array => $this->siteProbe !== null ? ($this->siteProbe)() : $this->broken + ($this->current() === 'aaaaaaaaaaaa' ? [] : $this->failing),
            keep: $keep, sitesDir: $this->base . '/sites', siteKeep: $siteKeep, siteAssetRoots: $assetRoots);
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

    /** A site's files: site.json and one template saying $word. */
    private function siteFiles(string $dir, string $word): string
    {
        mkdir($dir . '/templates', 0777, true);
        file_put_contents($dir . '/site.json', '{"name": "demo"}');
        file_put_contents($dir . '/templates/home.twig', $word);
        return $dir;
    }

    private function siteWord(): string
    {
        return (string) file_get_contents($this->base . '/sites/demo/templates/home.twig');
    }

    public function testASiteIsDeployedUnderTheLockOfReleasesAndItsFilesKept(): void
    {
        $this->siteFiles($this->base . '/sites/demo', 'old');
        $result = $this->release()->site('demo', $this->siteFiles($this->base . '/up/1', 'new'), 'test');
        $this->assertSame('new', $this->siteWord());
        $this->assertSame('old', file_get_contents($result['kept'] . '/templates/home.twig'), 'the running files are kept');
        $this->assertSame(['aaaaaaaaaaaa site:sync demo', 'aaaaaaaaaaaa htaccess', 'aaaaaaaaaaaa cache:purge demo'], $this->ran, 'its row synced and its pages removed by the running release');
        $this->assertStringContainsString('"result":"site_released"', (string) file_get_contents($this->base . '/var/releases.log'));
        $this->assertTrue($this->release()->site('demo', $this->base . '/up/1', 'test')['unchanged'], 'the same files again change nothing');
        $this->assertSame([], glob($this->base . '/sites/.demo.new-*'), 'nothing staged is left');
    }

    public function testASiteThatStopsAnsweringGetsItsFilesBack(): void
    {
        $this->siteFiles($this->base . '/sites/demo', 'old');
        $this->siteProbe = fn (): array => $this->siteWord() === 'bad' ? ['demo.example' => '500'] : [];
        try {
            $this->release()->site('demo', $this->siteFiles($this->base . '/up/1', 'bad'), 'test');
            $this->fail('files that break the site are kept');
        } catch (OperationError $e) {
            $this->assertSame('site_failing', $e->error);
        }
        $this->assertSame('old', $this->siteWord());
        $this->assertCount(1, glob($this->base . '/var/sites/demo/*-failed'), 'the failed files are kept to look at');
    }

    private function htaccess(): string
    {
        return (string) file_get_contents($this->root . '/.htaccess');
    }

    public function testASiteDeployedWithAnotherPolicyWritesTheHtaccess(): void
    {
        $this->policyOfSite = true;
        $this->siteFiles($this->base . '/sites/demo', 'old');
        file_put_contents($this->root . '/.htaccess', "policy old\n");
        $this->release()->site('demo', $this->siteFiles($this->base . '/up/1', 'new'), 'test');
        $this->assertSame("policy new\n", $this->htaccess());
        $kept = glob($this->base . '/var/htaccess.*');
        $this->assertCount(1, $kept);
        $this->assertSame("policy old\n", file_get_contents($kept[0]), 'the one before is kept');
        $this->release()->siteRollback('demo', 'test');
        $this->assertSame("policy old\n", $this->htaccess(), 'a rollback brings the policy back');
    }

    public function testAPolicyThatBreaksTheSiteGoesBackWithItsFiles(): void
    {
        $this->policyOfSite = true;
        $this->siteFiles($this->base . '/sites/demo', 'old');
        file_put_contents($this->root . '/.htaccess', "policy old\n");
        $this->siteProbe = fn (): array => $this->htaccess() === "policy bad\n" ? ['demo.example' => '500'] : [];
        try {
            $this->release()->site('demo', $this->siteFiles($this->base . '/up/1', 'bad'), 'test');
            $this->fail('a policy that breaks the site is kept');
        } catch (OperationError $e) {
            $this->assertSame('site_failing', $e->error);
        }
        $this->assertSame("policy old\n", $this->htaccess());
        $this->assertContains("policy old\n", array_map('file_get_contents', glob($this->base . '/var/htaccess.*')), 'the first is not written over');
    }

    public function testASiteGoesBackToItsEarlierFiles(): void
    {
        $this->siteFiles($this->base . '/sites/demo', 'old');
        $this->release()->site('demo', $this->siteFiles($this->base . '/up/1', 'new'), 'test');
        $result = $this->release()->siteRollback('demo', 'test');
        $this->assertSame('old', $this->siteWord());
        $this->assertSame([], $result['failing']);
        $this->assertStringContainsString('"result":"site_rolled_back"', (string) file_get_contents($this->base . '/var/releases.log'));
    }

    private function assetSource(string $dir, string $word, array $assets): string
    {
        $this->siteFiles($dir, $word);
        mkdir($dir . '/assets');
        foreach ($assets as $name => $bytes) {
            file_put_contents($dir . '/assets/' . $name, $bytes);
        }
        return $dir;
    }

    private function adoptAssets(): Release
    {
        $this->siteFiles($this->base . '/sites/demo', 'old');
        mkdir($this->root . '/assets');
        file_put_contents($this->root . '/assets/app.js', 'old code');
        file_put_contents($this->root . '/assets/data.js', 'unmanaged data');
        $r = $this->release(assetRoots: ['demo' => 'assets']);
        $r->site('demo', $this->assetSource($this->base . '/up/adopt', 'old', ['app.js' => 'old code']), 'test', true);
        return $r;
    }

    public function testAssetAdoptionPublicationAndRollbackPreserveUnmanagedData(): void
    {
        $r = $this->adoptAssets();
        $new = $this->assetSource($this->base . '/up/new', 'new', ['app.js' => 'new code', 'new.css' => 'new style']);
        $result = $r->site('demo', $new, 'test', true);
        $this->assertSame(['app.js', 'new.css'], $result['assets']);
        $this->assertSame('new code', file_get_contents($this->root . '/assets/app.js'));
        $this->assertSame('new style', file_get_contents($this->root . '/assets/new.css'));
        $this->assertSame('unmanaged data', file_get_contents($this->root . '/assets/data.js'));
        $this->assertTrue($r->site('demo', $new, 'test', true)['unchanged']);
        $r->site('demo', $this->siteFiles($this->base . '/up/template', 'template only'), 'test');
        $this->assertSame('new code', file_get_contents($this->base . '/sites/demo/assets/app.js'));
        $r->siteRollback('demo', 'test');
        $this->assertSame('new', $this->siteWord());
        $this->assertSame('new code', file_get_contents($this->root . '/assets/app.js'));
        $r->siteRollback('demo', 'test');
        $this->assertSame('old', $this->siteWord());
        $this->assertSame('old code', file_get_contents($this->root . '/assets/app.js'));
        $this->assertFileDoesNotExist($this->root . '/assets/new.css');
        $this->assertSame('unmanaged data', file_get_contents($this->root . '/assets/data.js'));
    }

    public function testFailedAssetPublicationRestoresExactPriorBytes(): void
    {
        $r = $this->adoptAssets();
        $this->siteProbe = fn (): array => $this->siteWord() === 'bad' ? ['demo.example' => '500'] : [];
        try {
            $r->site('demo', $this->assetSource($this->base . '/up/bad', 'bad', ['app.js' => 'bad code', 'bad.css' => 'bad style']), 'test', true);
            $this->fail('broken asset publication stayed');
        } catch (OperationError $e) {
            $this->assertSame('site_failing', $e->error);
        }
        $this->assertSame('old', $this->siteWord());
        $this->assertSame('old code', file_get_contents($this->root . '/assets/app.js'));
        $this->assertFileDoesNotExist($this->root . '/assets/bad.css');
        $this->assertSame('unmanaged data', file_get_contents($this->root . '/assets/data.js'));
    }

    public function testAssetPublicationRefusesCollisionDriftAndNonCode(): void
    {
        $r = $this->adoptAssets();
        foreach ([
            ['collision', ['data.js' => 'overwrite'], 'site_assets_drift'],
            ['noncode', ['photo.jpg' => 'photo'], 'site_assets_source'],
        ] as [$name, $assets, $error]) {
            try {
                $r->site('demo', $this->assetSource($this->base . '/up/' . $name, 'bad', $assets), 'test', true);
                $this->fail('invalid source published');
            } catch (OperationError $e) {
                $this->assertSame($error, $e->error);
            }
        }
        file_put_contents($this->root . '/assets/app.js', 'manual drift');
        try {
            $r->site('demo', $this->assetSource($this->base . '/up/drift', 'bad', ['app.js' => 'new code']), 'test', true);
            $this->fail('drift overwritten');
        } catch (OperationError $e) {
            $this->assertSame('site_assets_drift', $e->error);
        }
        $this->assertSame('old', $this->siteWord());
        $this->assertSame('manual drift', file_get_contents($this->root . '/assets/app.js'));
        $this->assertSame('unmanaged data', file_get_contents($this->root . '/assets/data.js'));
    }

    public function testSiteRollbackRefusesDriftAndReturnsTheNewerSiteWhenThePreviousFails(): void
    {
        $r = $this->adoptAssets();
        $r->site('demo', $this->assetSource($this->base . '/up/new', 'new', ['app.js' => 'new code']), 'test', true);
        file_put_contents($this->root . '/assets/app.js', 'manual drift');
        try {
            $r->siteRollback('demo', 'test');
            $this->fail('rollback overwrote drift');
        } catch (OperationError $e) {
            $this->assertSame('site_assets_drift', $e->error);
        }
        $this->assertSame('new', $this->siteWord());
        $this->assertSame('manual drift', file_get_contents($this->root . '/assets/app.js'));
        file_put_contents($this->root . '/assets/app.js', 'new code');
        $this->siteProbe = fn (): array => $this->siteWord() === 'old' ? ['demo.example' => '500'] : [];
        try {
            $r->siteRollback('demo', 'test');
            $this->fail('a failing rollback stayed');
        } catch (OperationError $e) {
            $this->assertSame('site_failing', $e->error);
        }
        $this->assertSame('new', $this->siteWord());
        $this->assertSame('new code', file_get_contents($this->root . '/assets/app.js'));
        $this->siteProbe = null;
        $r->siteRollback('demo', 'test');
        $this->assertSame('old', $this->siteWord());
        $this->assertSame('old code', file_get_contents($this->root . '/assets/app.js'));
    }

    public function testAssetPublicationNeedsAnExplicitNonOverlappingRoot(): void
    {
        $this->adoptAssets();
        $source = $this->assetSource($this->base . '/up/root', 'new', ['app.js' => 'new code']);
        foreach ([[], ['demo' => 'assets', 'other' => 'assets/other']] as $roots) {
            try {
                $this->release(assetRoots: $roots)->site('demo', $source, 'test', true);
                $this->fail('unconfigured or overlapping root accepted');
            } catch (OperationError $e) {
                $this->assertSame('site_assets_unconfigured', $e->error);
            }
        }
        $this->assertSame('old code', file_get_contents($this->root . '/assets/app.js'));
    }

    public function testVersionedCodeMustMatchItsContentAndCannotBeOverwritten(): void
    {
        $r = $this->adoptAssets();
        $name = 'app-' . substr(hash('sha256', 'version one'), 0, 10) . '.js';
        $r->site('demo', $this->assetSource($this->base . '/up/versioned', 'new', [$name => 'version one']), 'test', true);
        try {
            $r->site('demo', $this->assetSource($this->base . '/up/wrong-version', 'bad', [$name => 'different']), 'test', true);
            $this->fail('versioned URL overwritten');
        } catch (OperationError $e) {
            $this->assertSame('site_assets_version', $e->error);
        }
        $this->assertSame('version one', file_get_contents($this->root . '/assets/' . $name));
        $this->assertSame('new', $this->siteWord());
    }

    public function testFailedSiteRefreshRollsBack(): void
    {
        $r = $this->adoptAssets();
        $this->failRefreshWord = 'bad';
        try {
            $r->site('demo', $this->assetSource($this->base . '/up/refresh', 'bad', ['app.js' => 'bad code']), 'test', true);
            $this->fail('failed refresh reported success');
        } catch (OperationError $e) {
            $this->assertSame('site_refresh', $e->error);
        }
        $this->assertSame('old', $this->siteWord());
        $this->assertSame('old code', file_get_contents($this->root . '/assets/app.js'));
    }

    public function testRetentionPreservesActualRollbackAndIgnoresUnrecognizedFiles(): void
    {
        $r = $this->release(keep: 5);
        $r->release(str_repeat('b', 40), 'test');
        $r->release(str_repeat('c', 40), 'test');
        $r->release(str_repeat('d', 40), 'test');
        // mtime alone must not select the previous running release.
        touch($this->base . '/releases/aaaaaaaaaaaa', time() + 100);
        $this->tree($this->base . '/releases/eeeeeeeeeeee', 'unknown');
        $this->siteFiles($this->base . '/sites/demo', 'live');
        $old = $this->siteFiles($this->base . '/var/sites/demo/20261201T000000Z', 'old');
        $previous = $this->siteFiles($this->base . '/var/sites/demo/20261202T000000Z', 'previous');
        $failed = $this->siteFiles($this->base . '/var/sites/demo/20261203T000000Z-failed', 'failed');
        $unknown = $this->siteFiles($this->base . '/var/sites/demo/manual', 'unknown');
        $r = $this->release(keep: 2, siteKeep: 1);
        $preview = $r->retention(true, 'test', ['demo']);
        $this->assertEqualsCanonicalizing(['aaaaaaaaaaaa', 'bbbbbbbbbbbb'], $preview['eligible']['releases']);
        $this->assertEqualsCanonicalizing([basename($old), basename($failed)], $preview['eligible']['sites']['demo']);
        $this->assertDirectoryExists($old);
        $this->assertSame($preview['eligible'], $r->retention(false, 'test', ['demo'])['removed']);
        $this->assertDirectoryDoesNotExist($old);
        $this->assertDirectoryDoesNotExist($failed);
        $this->assertDirectoryExists($previous);
        $this->assertDirectoryExists($unknown);
        $this->assertDirectoryExists($this->base . '/releases/eeeeeeeeeeee');
        $this->assertSame('dddddddddddd', $this->current());
        $this->assertSame('cccccccccccc', $r->rollback('test')['release']);
        $r->siteRollback('demo', 'test');
        $this->assertSame('previous', $this->siteWord());
    }

    public function testRetentionDoesNotRemoveFilesWhenSitesFail(): void
    {
        $r = $this->release();
        $r->release(str_repeat('b', 40), 'test');
        $r->release(str_repeat('c', 40), 'test');
        $this->broken = ['demo.example' => '500'];
        $this->expectException(OperationError::class);
        $this->release(keep: 2)->retention(false, 'test', []);
    }

    public function testOnlyTheFilesOfASiteAndOnlyBySiteKey(): void
    {
        mkdir($this->base . '/up/empty', 0777, true);
        foreach ([['demo', $this->base . '/up/empty', 'site_files'], ['../etc', $this->siteFiles($this->base . '/up/2', 'x'), 'site_key']] as [$key, $from, $error]) {
            try {
                $this->release()->site($key, $from, 'test');
                $this->fail("{$key} from {$from} is deployed");
            } catch (OperationError $e) {
                $this->assertSame($error, $e->error);
            }
        }
    }
}
