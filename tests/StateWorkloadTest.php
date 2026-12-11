<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\State\DirectoryStore;
use Ramonak\State\Repository;

require_once __DIR__ . '/StateRegionModel.php';

/** Reproducible, wholly synthetic 30-state workload; never opens a configured installation. */
final class StateWorkloadTest extends TestCase
{
    private static function bytes(string $seed, int $n): string
    {
        $out = '';
        for ($i = 0; strlen($out) < $n; $i++) $out .= hash('sha256', $seed . ':' . $i, true);
        return substr($out, 0, $n);
    }

    private static function body(int $id, int $day): string
    {
        return str_repeat('Synthetic article paragraph about application state. ', 4)
            . bin2hex(self::bytes("$id:$day", 90 + ($id * 17 + $day * 31) % 320));
    }

    private static function capture(\SQLite3 $db, string $path, array $media, int $revision): array
    {
        $to = new \SQLite3($path);
        try {
            self::assertTrue($db->backup($to));
            self::assertSame('ok', $to->querySingle('PRAGMA integrity_check'));
        } finally { $to->close(); }
        $bytes = file_get_contents($path);
        unlink($path);
        $sql = "CREATE TABLE article(id INTEGER PRIMARY KEY, body TEXT);\n";
        $rows = $db->query('SELECT id,body FROM article ORDER BY id');
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $sql .= 'INSERT INTO article VALUES(' . $row['id'] . ",'" . \SQLite3::escapeString($row['body']) . "');\n";
        }
        $rows->finalize();
        return ['db/main.sqlite' => $bytes, 'db/ordered.sql' => $sql,
            'config/site.json' => json_encode(['revision' => $revision, 'language' => 'en'], JSON_THROW_ON_ERROR)] + $media;
    }

    /** Layout-only comparison: neither an alternate encrypted format nor its performance benchmark.
     * Same parent-only dedup, full pack reads at restore. Count new raw/compressed pack bytes,
     * not encrypted manifests, headers or provider requests. */
    private static function layout(array $entries, array &$previous, int $size, int $packLimit, bool $cdc): array
    {
        static $gear = null;
        if ($gear === null) {
            $gear = [];
            for ($i=0; $i<256; $i++) $gear[] = unpack('N', hash('sha256', 'gear:'.$i, true))[1];
        }
        $current = [];
        $pack = '';
        $new = $packed = $packs = $refs = 0;
        $flush = static function () use (&$pack, &$packed, &$packs): void {
            if ($pack === '') return;
            $packed += strlen(gzcompress($pack,3));
            $packs++;
            $pack = '';
        };
        foreach ($entries as $bytes) {
            $n = strlen($bytes);
            $start = 0;
            while ($start < $n) {
                if (!$cdc) $end = min($n,$start+$size);
                else {
                    $end = $start;
                    $h = 0;
                    $max = min($n,$start+4*$size);
                    while ($end < $max) {
                        $h = (($h << 1) + $gear[ord($bytes[$end])]) & 0xffffffff;
                        $end++;
                        if ($end-$start >= intdiv($size,4) && ($h & ($size-1)) === 0) break;
                    }
                }
                $part = substr($bytes,$start,$end-$start);
                $id = hash('sha256',$part);
                $refs++;
                if (!isset($current[$id]) && !isset($previous[$id])) {
                    if (strlen($pack)+strlen($part)>$packLimit) $flush();
                    $pack .= $part;
                    $new += strlen($part);
                }
                $current[$id] = true;
                $start=$end;
            }
        }
        $flush();
        $previous=$current;
        return ['new_raw'=>$new,'compressed'=>$packed,'packs'=>$packs,'refs'=>$refs];
    }

    public function testThirtyStatesWithDatabaseAndMedia(): void
    {
        $root = sys_get_temp_dir().'/state-workload-'.bin2hex(random_bytes(8));
        mkdir($root,0700);
        foreach (['objects','stream-objects','region-objects','prepared','recovered'] as $d) mkdir($root.'/'.$d,0700);
        $db = new \SQLite3($root.'/live.sqlite');
        $key = random_bytes(32);
        $media = [];
        for ($i=0;$i<8;$i++) $media['media/image-'.$i] = self::bytes('media-'.$i, 196608);
        $variants = ['fixed16k-4m'=>[16384,4194304,false], 'fixed64k-4m'=>[65536,4194304,false],
            'fixed256k-4m'=>[262144,4194304,false], 'fixed1m-4m'=>[1048576,4194304,false],
            'fixed64k-1m'=>[65536,1048576,false], 'cdc64k-4m'=>[65536,4194304,true]];
        $previous = $estimates = [];
        foreach ($variants as $name=>$v) {
            $previous[$name]=[];
            $estimates[$name]=['new_raw'=>0,'compressed'=>0,'packs'=>0,'max_refs'=>0];
        }
        $regionModels=self::regionModels();
        $parent=null;
        $streamParent=null;
        $regionParent=null;
        $regionTotals=['save_get'=>0,'save_put'=>0,'write_bytes'=>0,'save_read_bytes'=>0,'restore_get'=>0,'restore_bytes'=>0,'max_restore_get'=>0,'last_restore_get'=>0,'unchanged'=>0];
        $streamTotals=['new_raw'=>0,'read_bytes'=>0,'written_bytes'=>0,'save_get'=>0,'save_put'=>0,
            'restore_get'=>0,'restore_read_bytes'=>0,'unchanged'=>0,'max_restore_get'=>0];
        $streamSaveMs=$streamRestoreMs=[];
        $totals=['logical_bytes'=>0,'new_raw'=>0,'read_bytes'=>0,'written_bytes'=>0,'save_get'=>0,'save_put'=>0,
            'restore_get'=>0,'restore_read_bytes'=>0,'unchanged'=>0,'max_restore_get'=>0];
        $saveMs=$restoreMs=[];
        $firstSize=0;
        try {
            $db->exec('PRAGMA journal_mode=WAL; CREATE TABLE article(id INTEGER PRIMARY KEY,body TEXT)');
            $insert=$db->prepare('INSERT OR REPLACE INTO article VALUES(:id,:body)');
            $write=static function(int $id,int $day) use ($insert):void {
                $insert->bindValue(':id',$id,SQLITE3_INTEGER);
                $insert->bindValue(':body',self::body($id,$day),SQLITE3_TEXT);
                $insert->execute()->finalize();
                $insert->reset();
            };
            $db->exec('BEGIN');
            for($i=1;$i<=1600;$i++) $write($i,0);
            $db->exec('COMMIT');
            $revision=0;
            for($day=0;$day<30;$day++) {
                if ($day>0 && $day%7!==0) {
                    $db->exec('BEGIN');
                    for($i=0;$i<5;$i++) $write(1+(($day*53+$i*317)%1600),$day);
                    if($day%5===0) $write(1600+$day,$day);
                    if($day===15) $db->exec('DELETE FROM article WHERE id BETWEEN 50 AND 79');
                    $db->exec('COMMIT');
                    if($day===15) $db->exec('VACUUM');
                    if($day%6===0) $media['media/image-'.($day%8)] = self::bytes('changed-'.$day,196608);
                    if($day%9===0) $revision++;
                }
                $entries=self::capture($db,$root.'/capture.sqlite',$media,$revision);
                ksort($entries,SORT_STRING);
                foreach($regionModels as $model) self::assertSame($entries,$model->restore($model->save($entries)));
                $store=new DirectoryStore($root.'/objects');
                $before=hrtime(true);
                $result=(new Repository($store,$key))->save($entries,$parent);
                $saveMs[]=(hrtime(true)-$before)/1e6;
                $c=$store->counters();
                self::assertSame($parent===null?0:1,$c['gets']);
                if($result['unchanged']) self::assertSame(0,$c['puts']);
                else self::assertSame($result['new_packs']+1,$c['puts']);
                $totals['logical_bytes']+=$result['logical_bytes'];
                $totals['new_raw']+=$result['new_block_bytes'];
                $totals['read_bytes']+=$c['read_bytes'];
                $totals['written_bytes']+=$c['written_bytes'];
                $totals['save_get']+=$c['gets'];
                $totals['save_put']+=$c['puts'];
                $totals['unchanged']+=(int)$result['unchanged'];
                if($day===0) $firstSize=$result['logical_bytes'];
                $parent=$result['state'];
                $store=new DirectoryStore($root.'/objects');
                $before=hrtime(true);
                $restored=(new Repository($store,$key))->restore($parent);
                $restoreMs[]=(hrtime(true)-$before)/1e6;
                self::assertSame($entries,$restored);
                // Open the actual restored database independently, not only compare bytes.
                file_put_contents($root.'/restored.sqlite',$restored['db/main.sqlite']);
                $check=new \SQLite3($root.'/restored.sqlite',SQLITE3_OPEN_READONLY);
                self::assertSame('ok',$check->querySingle('PRAGMA integrity_check'));
                self::assertSame($db->querySingle('SELECT count(*) FROM article'),$check->querySingle('SELECT count(*) FROM article'));
                $check->close();
                unlink($root.'/restored.sqlite');
                $c=$store->counters();
                $totals['restore_get']+=$c['gets'];
                $totals['restore_read_bytes']+=$c['read_bytes'];
                $totals['max_restore_get']=max($totals['max_restore_get'],$c['gets']);
                unset($restored);
                $files=[];
                foreach($entries as $name=>$bytes) {
                    $path=$root.'/prepared/'.hash('sha256',$name);
                    self::assertSame(strlen($bytes),file_put_contents($path,$bytes));
                    $files[$name]=['path'=>$path,'block_size'=>str_starts_with($name,'db/')?16384:Repository::BLOCK];
                }
                $store=new DirectoryStore($root.'/stream-objects');
                $before=hrtime(true);
                $result=(new Repository($store,$key))->saveFiles($files,$streamParent);
                $streamSaveMs[]=(hrtime(true)-$before)/1e6;
                $c=$store->counters();
                self::assertSame($streamParent===null?0:1,$c['gets']);
                self::assertSame($result['unchanged']?0:$result['new_packs']+1,$c['puts']);
                $streamTotals['new_raw']+=$result['new_block_bytes'];
                $streamTotals['read_bytes']+=$c['read_bytes'];
                $streamTotals['written_bytes']+=$c['written_bytes'];
                $streamTotals['save_get']+=$c['gets'];
                $streamTotals['save_put']+=$c['puts'];
                $streamTotals['unchanged']+=(int)$result['unchanged'];
                $streamParent=$result['state'];
                $store=new DirectoryStore($root.'/stream-objects');
                $before=hrtime(true);
                $recovered=(new Repository($store,$key))->restoreFiles($streamParent,$root.'/recovered');
                $streamRestoreMs[]=(hrtime(true)-$before)/1e6;
                foreach($entries as $name=>$bytes) self::assertSame(hash('sha256',$bytes),hash_file('sha256',$recovered['path'].'/'.$name));
                $check=new \SQLite3($recovered['path'].'/db/main.sqlite',SQLITE3_OPEN_READONLY);
                self::assertSame('ok',$check->querySingle('PRAGMA integrity_check'));
                self::assertSame($db->querySingle('SELECT count(*) FROM article'),$check->querySingle('SELECT count(*) FROM article'));
                $check->close();
                $c=$store->counters();
                $streamTotals['restore_get']+=$c['gets'];
                $streamTotals['restore_read_bytes']+=$c['read_bytes'];
                $streamTotals['max_restore_get']=max($streamTotals['max_restore_get'],$c['gets']);
                self::removeTree($recovered['path']);
                $store=new DirectoryStore($root.'/region-objects');
                $r=new Repository($store,$key);
                // Reproduce the earlier bundle model exactly, as a comparative test.
                foreach($files as $name=>&$file) if(!str_starts_with($name,'db/') && strlen($entries[$name])<=262144) $file['group']='small';
                unset($file);
                $saved=$r->saveRegionFiles($files,$regionParent);
                $c=$store->counters();
                self::assertSame($regionParent===null?0:1,$c['gets']);
                self::assertSame($saved['unchanged']?0:$saved['data_objects']+1,$c['puts']);
                $regionParent=$saved['state'];
                $regionTotals['save_get']+=$c['gets'];$regionTotals['save_put']+=$c['puts'];
                $regionTotals['write_bytes']+=$c['written_bytes'];$regionTotals['save_read_bytes']+=$c['read_bytes'];
                $regionTotals['unchanged']+=(int)$saved['unchanged'];
                $store=new DirectoryStore($root.'/region-objects');
                $recovered=(new Repository($store,$key))->restoreFiles($regionParent,$root.'/recovered');
                foreach($entries as $name=>$bytes) self::assertSame(hash('sha256',$bytes),hash_file('sha256',$recovered['path'].'/'.$name));
                $check=new \SQLite3($recovered['path'].'/db/main.sqlite',SQLITE3_OPEN_READONLY);
                self::assertSame('ok',$check->querySingle('PRAGMA integrity_check'));
                self::assertSame($db->querySingle('SELECT count(*) FROM article'),$check->querySingle('SELECT count(*) FROM article'));
                $check->close();
                $c=$store->counters();$regionTotals['last_restore_get']=$c['gets'];
                $regionTotals['restore_get']+=$c['gets'];$regionTotals['restore_bytes']+=$c['read_bytes'];
                $regionTotals['max_restore_get']=max($regionTotals['max_restore_get'],$c['gets']);
                self::removeTree($recovered['path']);
                foreach($variants as $name=>[$size,$pack,$cdc]) {
                    $e=self::layout($entries,$previous[$name],$size,$pack,$cdc);
                    foreach(['new_raw','compressed','packs'] as $k) $estimates[$name][$k]+=$e[$k];
                    $estimates[$name]['max_refs']=max($estimates[$name]['max_refs'],$e['refs']);
                }
            }
            self::assertSame($totals['new_raw'],$estimates['fixed256k-4m']['new_raw']);
            self::assertSame(29,$totals['save_get']);
            self::assertLessThan($totals['logical_bytes'],$totals['new_raw']);
            self::assertSame(29,$streamTotals['save_get']);
            self::assertSame(29,$regionTotals['save_get']);
            self::assertSame($streamTotals['unchanged'],$regionTotals['unchanged']);
            self::assertLessThan($streamTotals['restore_get'],$regionTotals['restore_get']);
            self::assertSame($totals['unchanged'],$streamTotals['unchanged']);
            self::assertLessThan($totals['written_bytes'],$streamTotals['written_bytes']);
            sort($saveMs);sort($restoreMs);sort($streamSaveMs);sort($streamRestoreMs);
            fwrite(STDERR,"\nSTATE_WORKLOAD ".json_encode(['states'=>30,'first_bytes'=>$firstSize,
                'actual'=>$totals,'median_save_ms'=>round(($saveMs[14]+$saveMs[15])/2,1),
                'median_restore_ms'=>round(($restoreMs[14]+$restoreMs[15])/2,1),
                'process_peak_bytes'=>memory_get_peak_usage(true),'layouts'=>$estimates,'stream'=>$streamTotals,
                'stream_median_save_ms'=>round(($streamSaveMs[14]+$streamSaveMs[15])/2,1),
                'stream_median_restore_ms'=>round(($streamRestoreMs[14]+$streamRestoreMs[15])/2,1),
                'regions'=>array_map(static fn($m)=>$m->report(),$regionModels),'v3'=>$regionTotals],JSON_THROW_ON_ERROR)."\n");
        } finally {
            $db->close();
            self::removeTree($root);
        }
    }

    private static function removeTree(string $root): void
    {
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $f) {
            if($f->isDir()&&!$f->isLink()) rmdir($f->getPathname());
            else unlink($f->getPathname());
        }
        rmdir($root);
    }


    private static function regionModels(): array
    {
        return [
            'full-4m'=>new StateRegionModel(4194304,0.0),
            'delta-1m-25'=>new StateRegionModel(1048576,0.25),
            'delta-4m-25'=>new StateRegionModel(4194304,0.25),
            'delta-4m-50'=>new StateRegionModel(4194304,0.5),
            'bundle-4m-25'=>new StateRegionModel(4194304,0.25,true),
        ];
    }

    public function testLongRegionHistoryAndReversion(): void
    {
        // 180 synthetic states, 4 MiB page-like file, repeated hot and scattered changes,
        // truncation, regrowth, complete reversion. Compressible but distinct blocks.
        $blocks=[];
        for($i=0;$i<256;$i++) $blocks[]=str_repeat(self::bytes('long-base-'.$i,1024),16);
        $base=$blocks;
        $models=self::regionModels();
        // Compare with actual experiment-2 on the same bytes via bounded in-memory test store.
        $store=new class implements \Ramonak\State\ObjectStore {
            public array $objects=[];
            public int $gets=0,$puts=0,$read=0,$written=0;
            public function put(string $name,string $bytes):void {
                if(isset($this->objects[$name]) && $this->objects[$name]!==$bytes) throw new \RuntimeException('Object conflict');
                $this->objects[$name]=$bytes;$this->puts++;$this->written+=strlen($bytes);
            }
            public function get(string $name):string {
                $bytes=$this->objects[$name]??throw new \RuntimeException('Missing object');
                $this->gets++;$this->read+=strlen($bytes);return $bytes;
            }
        };
        $key=random_bytes(32);
        $root=sys_get_temp_dir().'/state-region-long-'.bin2hex(random_bytes(8));
        mkdir($root,0700);
        $parent=null;
        $regionParent=null;
        mkdir($root.'/region-objects',0700);
        $regionStats=['save_get'=>0,'save_put'=>0,'write_bytes'=>0,'save_read_bytes'=>0,'restore_get'=>0,'restore_bytes'=>0,'max_restore_get'=>0,'last_restore_get'=>0,'unchanged'=>0];
        $stats=['save_get'=>0,'save_put'=>0,'write_bytes'=>0,'save_read_bytes'=>0,'restore_get'=>0,'restore_bytes'=>0,'max_restore_get'=>0,'last_restore_get'=>0,'unchanged'=>0];
        $history=[];
        try {
            for($day=0;$day<180;$day++) {
                if ($day>0 && ($day%10!==0 || $day===60 || $day===90)) {
                    $i=($day%3===0)?7:($day*37)%count($blocks);
                    $blocks[$i]=str_repeat(self::bytes('long-change-'.$day,1024),16);
                    if($day===60) $blocks=array_slice($blocks,0,240);
                    if($day===61) $blocks=array_merge($blocks,array_slice($base,240));
                    if($day===90) $blocks=$base;
                }
                $entries=['db/main'=>implode('',$blocks),'config/site.json'=>'{}','media/cover'=>str_repeat('static-fixture',8192)];
                ksort($entries,SORT_STRING);
                foreach($models as $model) self::assertSame($entries,$model->restore($model->save($entries)));
                $files=[];
                foreach($entries as $name=>$bytes) {
                    $path=$root.'/'.hash('sha256',$name);
                    self::assertSame(strlen($bytes),file_put_contents($path,$bytes));
                    $files[$name]=['path'=>$path,'block_size'=>str_starts_with($name,'db/')?16384:Repository::BLOCK];
                }
                $before=[$store->gets,$store->puts,$store->read,$store->written];
                $r=new Repository($store,$key);
                $saved=$r->saveFiles($files,$parent);
                $parent=$saved['state'];
                $history[]=$parent;
                $stats['save_get']+=$store->gets-$before[0];$stats['save_put']+=$store->puts-$before[1];
                $stats['save_read_bytes']+=$store->read-$before[2];$stats['write_bytes']+=$store->written-$before[3];
                $stats['unchanged']+=(int)$saved['unchanged'];
                $before=[$store->gets,$store->read];
                self::assertSame($entries,$r->restore($parent));
                $stats['last_restore_get']=$store->gets-$before[0];
                $stats['restore_get']+=$stats['last_restore_get'];
                $stats['max_restore_get']=max($stats['max_restore_get'],$stats['last_restore_get']);
                $stats['restore_bytes']+=$store->read-$before[1];
                $regionStore=new DirectoryStore($root.'/region-objects');
                $r3=new Repository($regionStore,$key);
                foreach($files as $name=>&$file) if(!str_starts_with($name,'db/')) $file['group']='small';
                unset($file);
                $saved=$r3->saveRegionFiles($files,$regionParent);
                $regionParent=$saved['state'];$c=$regionStore->counters();
                $regionStats['save_get']+=$c['gets'];$regionStats['save_put']+=$c['puts'];
                $regionStats['write_bytes']+=$c['written_bytes'];$regionStats['save_read_bytes']+=$c['read_bytes'];
                $regionStats['unchanged']+=(int)$saved['unchanged'];
                $regionStore=new DirectoryStore($root.'/region-objects');
                self::assertSame($entries,(new Repository($regionStore,$key))->restore($regionParent));
                $c=$regionStore->counters();$regionStats['last_restore_get']=$c['gets'];
                $regionStats['restore_get']+=$c['gets'];$regionStats['restore_bytes']+=$c['read_bytes'];
                $regionStats['max_restore_get']=max($regionStats['max_restore_get'],$c['gets']);
            }
            self::assertSame(179,$stats['save_get']);
            self::assertSame(179,$regionStats['save_get']);
            self::assertLessThan($stats['restore_get'],$regionStats['restore_get']);
            self::assertLessThan($stats['write_bytes'],$regionStats['write_bytes']);
            // Reopen a historical state independently, after all later writes.
            $r=new Repository($store,$key);
            self::assertSame(implode('',$base),$r->restore($history[0])['db/main']);
            $stats['all_history_bytes']=array_sum(array_map('strlen',$store->objects));
            fwrite(STDERR,"\nSTATE_REGION_LONG ".json_encode(['states'=>180,'v2'=>$stats,
                'regions'=>array_map(static fn($m)=>$m->report(),$models),'v3'=>$regionStats],JSON_THROW_ON_ERROR)."\n");
        } finally { self::removeTree($root); }
    }

    public function testRegionModelReturnsToBasisAndRetainsHistory(): void
    {
        $model=new StateRegionModel(4194304,0.5);
        $a=str_repeat('a',16384).self::bytes('region-base',65536);
        $b='x'.substr($a,1);
        $one=$model->save(['db/main'=>$a]);
        $two=$model->save(['db/main'=>$b]);
        $before=$model->report();
        $three=$model->save(['db/main'=>$a]);
        $after=$model->report();
        self::assertSame(1,$after['save_put']-$before['save_put']); // manifest only
        self::assertSame(['db/main'=>$a],$model->restore($three));
        self::assertSame(['db/main'=>$b],$model->restore($two));
        self::assertSame(['db/main'=>$a],$model->restore($one));
        $short=substr($a,0,50000);
        self::assertSame(['db/main'=>$short],$model->restore($model->save(['db/main'=>$short])));
    }

}
