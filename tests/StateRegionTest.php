<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\State\DirectoryStore;
use Ramonak\State\ObjectStore;
use Ramonak\State\Repository;

final class StateRegionTest extends TestCase
{
    private string $root;
    private string $key;

    protected function setUp(): void
    {
        $this->root=sys_get_temp_dir().'/state-region-v3-'.bin2hex(random_bytes(8));
        mkdir($this->root,0700);
        foreach (['input','output','objects'] as $d) mkdir($this->root.'/'.$d,0700);
        $this->key=random_bytes(32);
    }

    protected function tearDown(): void
    {
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->isDir()&&!$f->isLink()) rmdir($f->getPathname());
            else unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    private function source(string $name,string $bytes,?string $group=null): array
    {
        $path=$this->root.'/input/'.hash('sha256',$name);
        self::assertSame(strlen($bytes),file_put_contents($path,$bytes));
        return ['path'=>$path,'group'=>$group];
    }

    private function open(): array
    {
        $store=new DirectoryStore($this->root.'/objects');
        return [new Repository($store,$this->key),$store];
    }

    public function testCumulativePatchReversionAndHistory(): void
    {
        $base=random_bytes(1048576);
        $changed='x'.substr($base,1);
        // Ensure actual change even if random first byte happens to be x.
        $changed=chr(ord($base[0])^1).substr($base,1);
        $f=['db/main'=>$this->source('db/main',$base)];
        [$r,$store]=$this->open();
        $one=$r->saveRegionFiles($f);
        self::assertSame(1,$one['new_bases']);
        self::assertSame(2,$store->counters()['puts']);
        $f=['db/main'=>$this->source('db/main',$changed)];
        [$r,$store]=$this->open();
        $two=$r->saveRegionFiles($f,$one['state']);
        self::assertSame(1,$two['new_patches']);
        self::assertSame(1,$store->counters()['gets']);
        self::assertSame(2,$store->counters()['puts']);
        $changed2=substr_replace($changed,random_bytes(16384),32768,16384);
        $f=['db/main'=>$this->source('db/main',$changed2)];
        [$r,$store]=$this->open();
        $three=$r->saveRegionFiles($f,$two['state']);
        self::assertSame(1,$three['new_patches']);
        self::assertSame(1,$store->counters()['gets']);
        // Remove prior manifests: current state does not follow a chain.
        unlink($this->root.'/objects/state-'.$two['state']);
        [$r,$store]=$this->open();
        self::assertSame(['db/main'=>$changed2],$r->restore($three['state']));
        self::assertSame(3,$store->counters()['gets']);
        $f=['db/main'=>$this->source('db/main',$base)];
        [$r,$store]=$this->open();
        $four=$r->saveRegionFiles($f,$three['state']);
        self::assertSame(1,$four['reverted_regions']);
        self::assertSame(0,$four['data_objects']);
        self::assertSame(1,$store->counters()['puts']);
        [$r,$store]=$this->open();
        self::assertTrue($r->saveRegionFiles($f,$four['state'])['unchanged']);
        self::assertSame(1,$store->counters()['gets']);
        self::assertSame(0,$store->counters()['puts']);
        self::assertSame(['db/main'=>$base],$r->restore($four['state']));
        self::assertSame(['db/main'=>$base],$r->restore($one['state']));
        self::assertSame(['db/main'=>$changed2],$r->restore($three['state']));
        $short=substr($base,0,50000);
        $five=$r->saveRegionFiles(['db/main'=>$this->source('db/main',$short)],$four['state']);
        self::assertSame(1,$five['rebased_regions']);
        self::assertSame(['db/main'=>$short],$r->restore($five['state']));
    }

    public function testGroupedBoundaryEmptyAndRemoval(): void
    {
        $entries=[];$files=[];
        // 17 small files with non-dividing lengths; at least one crosses a region boundary.
        for($i=0;$i<18;$i++) {
            $name='media/item-'.sprintf('%02d',$i);
            $entries[$name]=random_bytes(250000);
            $files[$name]=$this->source($name,$entries[$name],'media');
        }
        $entries['media/zero']='';$files['media/zero']=$this->source('media/zero','','media');
        $entries['config/site']='config';$files['config/site']=$this->source('config/site','config','config');
        ksort($entries);
        [$r,$store]=$this->open();
        $saved=$r->saveRegionFiles($files);
        self::assertSame(3,$saved['new_bases']);
        self::assertSame(4,$store->counters()['puts']);
        [$r,$store]=$this->open();
        $out=$r->restoreFiles($saved['state'],$this->root.'/output');
        self::assertSame(4,$store->counters()['gets']);
        foreach($entries as $name=>$bytes) self::assertSame($bytes,file_get_contents($out['path'].'/'.$name));
        unset($files['media/item-01'],$entries['media/item-01']);
        $entries['media/item-04']='shorter';$files['media/item-04']=$this->source('media/item-04','shorter','media');
        $changed=$r->saveRegionFiles($files,$saved['state']);
        self::assertSame($entries,$r->restore($changed['state']));
        self::assertFileExists($out['path'].'/media/item-01');
    }

    public function testCompatibilityAndCorruptionRefusal(): void
    {
        $base=random_bytes(1048576);
        $f=['db/main'=>$this->source('db/main',$base)];
        [$r,$store]=$this->open();
        $v1=$r->save(['db/main'=>$base]);
        $v2=$r->saveFiles($f,$v1['state']);
        $v3=$r->saveRegionFiles($f,$v2['state']);
        foreach([$v1,$v2,$v3] as $v) self::assertSame(['db/main'=>$base],$r->restore($v['state']));
        $packs=glob($this->root.'/objects/pack-*');
        $delta=$r->saveRegionFiles(['db/main'=>$this->source('db/main',chr(ord($base[0])^1).substr($base,1))],$v3['state']);
        self::assertSame(1,$delta['new_patches']);
        $new=array_values(array_diff(glob($this->root.'/objects/pack-*'),$packs));
        self::assertCount(1,$new);
        $wrong=new Repository(new DirectoryStore($this->root.'/objects'),random_bytes(32));
        try {
            $wrong->restore($delta['state']);
            self::fail('Wrong key accepted');
        } catch (\RuntimeException $e) { self::assertSame('Object authentication failed',$e->getMessage()); }
        $bytes=file_get_contents($new[0]);$bytes[30]=chr(ord($bytes[30])^1);file_put_contents($new[0],$bytes);
        try {
            $r->restoreFiles($delta['state'],$this->root.'/output');
            self::fail('Damaged patch accepted');
        } catch (\RuntimeException $e) { self::assertSame('Object identity mismatch',$e->getMessage()); }
        self::assertSame(['.','..'],scandir($this->root.'/output'));
        self::assertSame(['db/main'=>$base],$r->restore($v3['state']));
    }

    public function testInterruptedCommitAndRebase(): void
    {
        $base=random_bytes(1048576);
        [$r,$store]=$this->open();
        $old=$r->saveRegionFiles(['db/main'=>$this->source('db/main',$base)]);
        $next=random_bytes(1048576);
        $files=['db/main'=>$this->source('db/main',$next)];
        $failing=new class($store) implements ObjectStore {
            public function __construct(private ObjectStore $store) {}
            public function put(string $name,string $bytes):void {
                if(str_starts_with($name,'state-')) throw new \RuntimeException('Interrupted manifest');
                $this->store->put($name,$bytes);
            }
            public function get(string $name):string {return $this->store->get($name);}
        };
        try {
            (new Repository($failing,$this->key))->saveRegionFiles($files,$old['state']);
            self::fail('Interrupted commit accepted');
        } catch (\RuntimeException $e) { self::assertSame('Interrupted manifest',$e->getMessage()); }
        self::assertCount(1,glob($this->root.'/objects/state-*'));
        self::assertSame(['db/main'=>$base],$r->restore($old['state']));
        $saved=$r->saveRegionFiles($files,$old['state']);
        self::assertSame(1,$saved['rebased_regions']);
        self::assertSame(0,$saved['new_patches']);
        self::assertSame(['db/main'=>$next],$r->restore($saved['state']));
        self::assertSame(['db/main'=>$base],$r->restore($old['state']));
    }

    public function testLargeStreamingState(): void
    {
        $path=$this->root.'/input/large';
        $h=fopen($path,'xb');
        try {
            for($i=0;$i<80*4;$i++) self::assertSame(262144,fwrite($h,random_bytes(262144)));
        } finally {fclose($h);}
        [$r,$store]=$this->open();
        $baseline=memory_get_usage();memory_reset_peak_usage();
        $t=hrtime(true);
        $one=$r->saveRegionFiles(['db/main'=>['path'=>$path]]);
        $ms=(hrtime(true)-$t)/1e6;$peak=memory_get_peak_usage()-$baseline;
        self::assertSame(21,$store->counters()['puts']);
        $h=fopen($path,'r+b');fseek($h,16384*12);fwrite($h,random_bytes(16384));fclose($h);
        [$r,$store]=$this->open();$t=hrtime(true);
        $two=$r->saveRegionFiles(['db/main'=>['path'=>$path]],$one['state']);
        $deltaMs=(hrtime(true)-$t)/1e6;$counts=$store->counters();
        self::assertSame(1,$counts['gets']);self::assertSame(2,$counts['puts']);
        self::assertSame(1,$two['new_patches']);self::assertSame(19,$two['reused_regions']);
        [$r,$store]=$this->open();$baseline=memory_get_usage();memory_reset_peak_usage();$t=hrtime(true);
        $out=$r->restoreFiles($two['state'],$this->root.'/output');
        $restoreMs=(hrtime(true)-$t)/1e6;$restorePeak=memory_get_peak_usage()-$baseline;
        self::assertSame(hash_file('sha256',$path),hash_file('sha256',$out['path'].'/db/main'));
        self::assertSame(22,$store->counters()['gets']);
        self::assertLessThan(48*1048576,$peak);self::assertLessThan(48*1048576,$restorePeak);
        fwrite(STDERR,"\nSTATE_V3_LARGE ".json_encode(['logical_bytes'=>$two['logical_bytes'],'delta'=>$counts,
            'restore'=>$store->counters(),'save_ms'=>round($ms,1),'delta_ms'=>round($deltaMs,1),'restore_ms'=>round($restoreMs,1),
            'save_peak_extra_bytes'=>$peak,'restore_peak_extra_bytes'=>$restorePeak],JSON_THROW_ON_ERROR)."\n");
    }
}
