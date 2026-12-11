<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Backup;
use Ramonak\Config;
use Ramonak\OperationError;

final class BackupTest extends TestCase
{
    private string $base;
    private \SQLite3 $live;
    private array $config;
    private array $calls = [];
    private ?array $snapshot = null;
    private array $files = [];
    private string $secret = 'synthetic-key-for-backup-test-only';
    private string $id;
    private int $now = 1800000000;
    private bool $failBackup = false;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/ramonak-backup-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/var', 0700, true);
        foreach (['current','cache','sites','shared'] as $d) mkdir($this->base . '/' . $d, 0700);
        file_put_contents($this->base . '/current/RELEASE', str_repeat('a', 40));
        file_put_contents($this->base . '/sites/site.json', '{}');
        $this->live = new \SQLite3($this->base . '/shared/live.sqlite');
        $this->live->exec('PRAGMA journal_mode=WAL; CREATE TABLE item(id INTEGER); INSERT INTO item VALUES(17)');
        file_put_contents($this->base . '/credential.json', json_encode(['key_id' => 'FixtureKey000001',
            'application_key' => $this->secret, 'bucket' => 'fixture-backups', 'prefix' => 'site/a/']));
        file_put_contents($this->base . '/password', str_repeat('p', 48));
        chmod($this->base . '/credential.json', 0600);
        chmod($this->base . '/password', 0600);
        $this->id = str_repeat('b', 64);
        $this->config = ['database' => ['dsn' => 'sqlite:' . $this->base . '/shared/live.sqlite'],
            'var_dir' => $this->base . '/var', 'cache_dir' => $this->base . '/cache',
            'backup' => ['restic' => '/fixture/restic', 'credential_file' => $this->base . '/credential.json',
                'password_file' => $this->base . '/password', 'sources' => [$this->base . '/sites']]];
    }

    protected function tearDown(): void
    {
        $this->live->close();
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    private function backup(): Backup
    {
        return new Backup(new Config($this->config), $this->base, function (array $args, array $env, ?string $output): string {
            $this->assertContains('--no-lock', $args);
            $this->assertContains('b2:fixture-backups:site/a/restic', $args);
            $this->assertStringNotContainsString($this->secret, implode(' ', $args));
            $this->assertSame($this->secret, $env['B2_ACCOUNT_KEY']);
            $this->calls[] = $args;
            if (in_array('backup', $args, true)) {
                if ($this->failBackup) throw new OperationError('backup_command_failed', 'Fixture failure', 502);
                $paths = array_slice($args, array_search('--', $args, true) + 1);
                $dir = $paths[0];
                $this->assertFileExists($dir . '/database.sqlite');
                $db = new \SQLite3($dir . '/database.sqlite', SQLITE3_OPEN_READONLY);
                $this->assertSame(17, $db->querySingle('SELECT id FROM item'));
                $db->close();
                $this->files = [];
                foreach (glob($dir . '/*') as $file) $this->files[basename($file)] = file_get_contents($file);
                $this->snapshot = ['id' => $this->id, 'time' => '2026-12-11T00:00:00Z', 'paths' => $paths];
                return json_encode(['message_type' => 'summary', 'snapshot_id' => substr($this->id, 0, 8)]) . "\n";
            }
            if (in_array('snapshots', $args, true)) return json_encode($this->snapshot ? [$this->snapshot] : []);
            if (in_array('restore', $args, true)) {
                $dir = $args[array_search('--target', $args, true) + 1] . $this->snapshot['paths'][0];
                mkdir($dir, 0700, true);
                foreach ($this->files as $name => $data) file_put_contents($dir . '/' . $name, $data);
            }
            return '';
        }, fn (): int => $this->now);
    }

    public function testBackupAndIsolatedRestore(): void
    {
        $b = $this->backup();
        $this->assertTrue($b->init()['initialized']);
        $this->assertSame(0, $b->status()['snapshots']);
        $result = $b->run();
        $this->assertSame($this->id, $result['snapshot']);
        $this->assertSame(1, $b->status()['snapshots']);
        $this->assertTrue($b->verify()['repository_verified']);
        $this->live->exec('UPDATE item SET id=18');
        $r = $b->restore($this->id);
        $this->assertTrue($r['database_verified']);
        $this->assertSame(18, $this->live->querySingle('SELECT id FROM item'));
        $this->assertStringNotContainsString($this->secret, json_encode($r));
        $this->assertFileExists($r['path'] . $this->snapshot['paths'][0] . '/database.sqlite');
        $this->files['database.sqlite'] .= 'changed';
        $this->expectException(OperationError::class);
        $b->restore($this->id);
    }

    public function testSourceOverlapRefused(): void
    {
        $this->config['backup']['sources'] = [$this->base . '/shared'];
        try { $this->backup()->run(); $this->fail('live database included'); }
        catch (OperationError $e) { $this->assertSame('backup_sources', $e->error); }
        $this->assertSame([], $this->calls);
    }

    public function testPublicCredentialRefused(): void
    {
        chmod($this->base . '/credential.json', 0644);
        clearstatcache();
        $this->expectException(OperationError::class);
        $this->backup();
    }

    public function testReleaseLockRefusesConcurrentBackup(): void
    {
        $h = fopen($this->base . '/var/release.lock', 'c+');
        flock($h, LOCK_EX);
        try { $this->backup()->verify(); $this->fail('backup ran under held release lock'); }
        catch (OperationError $e) { $this->assertSame('backup_busy', $e->error); }
        finally { fclose($h); }
    }

    public function testDailyScheduleAndFailureRetry(): void
    {
        $this->assertSame('schedule_disabled', $this->backup()->due()['skipped']);
        $this->config['backup']['schedule'] = true;
        $b = $this->backup();
        $this->assertTrue($b->due()['saved']);
        $n = count($this->calls);
        $this->assertSame('daily_backup_current', $b->due()['skipped']);
        $this->assertCount($n, $this->calls);
        $this->now += 86400;
        $this->failBackup = true;
        try { $b->due(); $this->fail('failure not reported'); }
        catch (OperationError $e) { $this->assertSame('backup_command_failed', $e->error); }
        $this->assertSame('backup_command_failed', $b->status()['local_state']['last_error']);
        $this->assertSame('retry_not_due', $b->due()['skipped']);
        $this->now += 3600;
        $this->failBackup = false;
        $this->assertTrue($b->due()['saved']);
        $this->assertNull($b->status()['local_state']['last_error']);
    }

    public function testAuxiliaryDatabaseIsSnapshottedAndVerified(): void
    {
        $aux = $this->base . '/shared/aux.sqlite';
        $conn = new \SQLite3($aux);
        $conn->exec('CREATE TABLE fixture(id INTEGER); INSERT INTO fixture VALUES(21)');
        $conn->close();
        $this->config['backup']['additional_databases'] = ['aux' => ['dsn' => 'sqlite:' . $aux]];
        $b = $this->backup();
        $this->assertSame(['aux'], $b->run()['additional_databases']);
        $r = $b->restore($this->id);
        $this->assertSame(['driver' => 'sqlite', 'database_verified' => true], $r['additional_databases']['aux']);
        $this->files['database-aux.sqlite'] .= 'changed';
        $this->expectException(OperationError::class);
        $b->restore($this->id);
    }

}
