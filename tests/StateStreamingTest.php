<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\State\DirectoryStore;
use Ramonak\State\Repository;

final class StateStreamingTest extends TestCase
{
    private string $root;
    private string $key;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/state-stream-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        foreach (['objects','input','output'] as $d) mkdir($this->root . '/' . $d, 0700);
        $this->key = random_bytes(32);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->isDir() && !$f->isLink()) rmdir($f->getPathname());
            else unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    public function testMixedBlocksAndOldFormatRecovery(): void
    {
        $r = new Repository(new DirectoryStore($this->root.'/objects'), $this->key);
        $data = random_bytes(Repository::BLOCK);
        $old = $r->save(['db/main' => $data, 'media/a' => $data]);
        file_put_contents($this->root.'/input/a', $data);
        $restored = $r->restoreFiles($old['state'], $this->root.'/output');
        self::assertSame($data, file_get_contents($restored['path'].'/db/main'));
        $files = ['db/main'=>['path'=>$this->root.'/input/a','block_size'=>16384],
            'media/a'=>['path'=>$this->root.'/input/a','block_size'=>Repository::BLOCK]];
        $store = new DirectoryStore($this->root.'/objects');
        $r = new Repository($store, $this->key);
        $next = $r->saveFiles($files, $old['state']);
        self::assertSame(16, $next['new_blocks']);
        self::assertSame(1, $next['reused_blocks']);
        self::assertSame(1, $store->counters()['gets']);
        self::assertSame(2, $store->counters()['puts']);
        self::assertSame(['db/main'=>$data,'media/a'=>$data], $r->restore($next['state']));
        $store = new DirectoryStore($this->root.'/objects');
        $r = new Repository($store, $this->key);
        self::assertTrue($r->saveFiles($files, $next['state'])['unchanged']);
        self::assertSame(1, $store->counters()['gets']);
        self::assertSame(0, $store->counters()['puts']);
    }

    private function makeFile(string $path, int $mib): void
    {
        $h = fopen($path,'xb');
        try {
            for ($i=0;$i<$mib*4;$i++) {
                self::assertSame(262144, fwrite($h,random_bytes(262144)));
            }
        } finally { fclose($h); }
    }

    public function testEightyMiBStateWithoutWholeStateMemory(): void
    {
        $db = $this->root.'/input/db';
        $media = $this->root.'/input/media';
        $this->makeFile($db,8);
        $this->makeFile($media,72);
        $files = ['db/main'=>['path'=>$db,'block_size'=>16384],
            'media/a'=>['path'=>$media,'block_size'=>1048576]];
        $store = new DirectoryStore($this->root.'/objects');
        $r = new Repository($store,$this->key);
        $baseline = memory_get_usage();
        memory_reset_peak_usage();
        $t = hrtime(true);
        $first = $r->saveFiles($files);
        $saveMs = (hrtime(true)-$t)/1e6;
        $savePeak = memory_get_peak_usage()-$baseline;
        $firstCounts = $store->counters();
        self::assertSame(80*1048576,$first['logical_bytes']);
        self::assertSame(0,$firstCounts['gets']);
        self::assertSame(21,$firstCounts['puts']);
        $h=fopen($db,'r+b');
        fseek($h,16384*12);
        self::assertSame(16384,fwrite($h,random_bytes(16384)));
        fclose($h);
        $store = new DirectoryStore($this->root.'/objects');
        $r = new Repository($store,$this->key);
        $t=hrtime(true);
        $next=$r->saveFiles($files,$first['state']);
        $deltaMs=(hrtime(true)-$t)/1e6;
        $deltaCounts=$store->counters();
        self::assertSame(1,$next['new_blocks']);
        self::assertSame(16384,$next['new_block_bytes']);
        self::assertSame(1,$deltaCounts['gets']);
        self::assertSame(2,$deltaCounts['puts']);
        $store = new DirectoryStore($this->root.'/objects');
        $r = new Repository($store,$this->key);
        $baseline = memory_get_usage();
        memory_reset_peak_usage();
        $t=hrtime(true);
        $restored=$r->restoreFiles($next['state'],$this->root.'/output');
        $restoreMs=(hrtime(true)-$t)/1e6;
        $restorePeak=memory_get_peak_usage()-$baseline;
        $restoreCounts=$store->counters();
        self::assertSame(hash_file('sha256',$db),hash_file('sha256',$restored['path'].'/db/main'));
        self::assertSame(hash_file('sha256',$media),hash_file('sha256',$restored['path'].'/media/a'));
        self::assertSame(22,$restoreCounts['gets']);
        self::assertLessThan(48*1048576,$savePeak);
        self::assertLessThan(48*1048576,$restorePeak);
        fwrite(STDERR,"\nSTATE_STREAM ".json_encode(['logical_bytes'=>$next['logical_bytes'],
            'first'=>$firstCounts,'delta'=>$deltaCounts,'restore'=>$restoreCounts,'new_raw'=>$next['new_block_bytes'],
            'save_ms'=>round($saveMs,1),'delta_ms'=>round($deltaMs,1),'restore_ms'=>round($restoreMs,1),
            'save_peak_extra_bytes'=>$savePeak,'restore_peak_extra_bytes'=>$restorePeak],JSON_THROW_ON_ERROR)."\n");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Use restoreFiles');
        $r->restore($next['state']);
    }

    public function testFailedRestoreLeavesNoPublishedOrPartialDirectory(): void
    {
        $r = new Repository(new DirectoryStore($this->root.'/objects'),$this->key);
        $saved = $r->save(['db/main'=>random_bytes(Repository::PACK+Repository::BLOCK),'empty'=>'']);
        $packs = glob($this->root.'/objects/pack-*');
        self::assertCount(2,$packs);
        unlink($packs[1]);
        try {
            $r->restoreFiles($saved['state'],$this->root.'/output');
            self::fail('Missing pack accepted');
        } catch (\RuntimeException $e) { self::assertSame('Missing or oversized object',$e->getMessage()); }
        self::assertSame(['.','..'],scandir($this->root.'/output'));
    }

    public function testFileDirectoryConflictAndSymlinkSourceAreRejected(): void
    {
        $store = new DirectoryStore($this->root.'/objects');
        $r = new Repository($store,$this->key);
        $saved = $r->save(['a'=>'file','a/b'=>'conflict']);
        try {
            $r->restoreFiles($saved['state'],$this->root.'/output');
            self::fail('Conflicting paths accepted');
        } catch (\RuntimeException $e) { self::assertSame('Conflicting logical paths',$e->getMessage()); }
        self::assertSame(['.','..'],scandir($this->root.'/output'));
        file_put_contents($this->root.'/input/source','test');
        symlink($this->root.'/input/source',$this->root.'/input/link');
        $before=$store->counters();
        try {
            $r->saveFiles(['a'=>['path'=>$this->root.'/input/link']]);
            self::fail('Symlink source accepted');
        } catch (\InvalidArgumentException $e) { self::assertSame('Source must be a readable regular file',$e->getMessage()); }
        self::assertSame($before,$store->counters());
    }
}
