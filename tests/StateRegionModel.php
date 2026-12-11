<?php
declare(strict_types=1);

namespace Ramonak\Tests;

/**
 * Test-only executable representation. Actual zlib payloads and JSON manifests, each with
 * 28 bytes of synthetic envelope overhead. No encryption or production-format authority.
 * Stable file-local regions, full basis and at most one cumulative patch per region.
 * A new manifest is committed last; only parent metadata is needed for writing.
 */
final class StateRegionModel
{
    private const BLOCK = 16384;
    private array $objects = [];
    /** @var resource */
    private $file;
    private array $sizes = [];
    private array $history = [];
    private array $stats = ['save_get'=>0,'save_put'=>0,'write_bytes'=>0,'save_read_bytes'=>0,
        'restore_get'=>0,'restore_bytes'=>0,'max_restore_get'=>0,'last_restore_get'=>0,
        'max_manifest_bytes'=>0,'unchanged'=>0,'bases'=>0,'patches'=>0,'resets'=>0];
    private ?string $parent = null;
    private int $gets = 0;
    private int $read = 0;

    public function __construct(private int $region, private float $threshold, private bool $bundle = false)
    {
        if (!in_array($region,[1048576,4194304],true) || $threshold < 0 || $threshold > 1) {
            throw new \InvalidArgumentException('Invalid experimental layout');
        }
        $this->file=tmpfile();
        if (!$this->file) throw new \RuntimeException('Cannot open private model file');
    }

    public function __destruct()
    {
        if (is_resource($this->file)) fclose($this->file);
    }

    private function put(string $payload): string
    {
        // Model the size, NOT the security, of the randomized envelope.
        $bytes = random_bytes(28).$payload;
        $id = hash('sha256',$bytes);
        if (fseek($this->file,0,SEEK_END)!==0) throw new \RuntimeException('Model seek failed');
        $offset=ftell($this->file);
        if ($offset===false || fwrite($this->file,$bytes)!==strlen($bytes)) throw new \RuntimeException('Model write failed');
        $this->objects[$id]=$offset;
        $this->sizes[$id] = strlen($bytes);
        $this->stats['save_put']++;
        $this->stats['write_bytes'] += strlen($bytes);
        return $id;
    }

    private function raw(string $id): string
    {
        $offset=$this->objects[$id]??throw new \RuntimeException('Missing model object');
        if (fseek($this->file,$offset)!==0) throw new \RuntimeException('Model seek failed');
        $bytes=stream_get_contents($this->file,$this->sizes[$id]);
        if ($bytes===false || strlen($bytes)!==$this->sizes[$id] || !hash_equals($id,hash('sha256',$bytes))) {
            throw new \RuntimeException('Model object identity mismatch');
        }
        return $bytes;
    }

    private function get(string $id): string
    {
        $bytes=$this->raw($id);
        $this->gets++;
        $this->read+=strlen($bytes);
        return substr($bytes,28);
    }

    private static function hashes(string $bytes): array
    {
        return array_map(static fn(string $b):string=>hash('sha256',$b),str_split($bytes,self::BLOCK));
    }

    private function basis(string $full, array $hashes, string $digest, int $size): array
    {
        $this->stats['bases']++;
        return ['size'=>$size,'digest'=>$digest,'basis'=>$this->put($full),'base_hashes'=>$hashes,'patch'=>null];
    }

    /** Optional stable small-file bundle isolates the object-count effect of tiny entries. */
    private function arrange(array $entries): array
    {
        ksort($entries,SORT_STRING);
        $mapping=[];
        if (!$this->bundle) return [$entries,$mapping];
        $small='';
        foreach ($entries as $name=>$bytes) {
            if (!str_starts_with($name,'db/') && strlen($bytes)<=262144) {
                $mapping[$name]=[strlen($small),strlen($bytes)];
                $small.=$bytes;
                unset($entries[$name]);
            }
        }
        if ($mapping) $entries['@small']=$small;
        ksort($entries,SORT_STRING);
        return [$entries,$mapping];
    }

    public function save(array $entries): string
    {
        [$entries,$mapping]=$this->arrange($entries);
        $this->gets=$this->read=0;
        $old=$this->parent===null?[]:json_decode($this->get($this->parent),true,64,JSON_THROW_ON_ERROR);
        $next=['entries'=>[],'mapping'=>$mapping];
        foreach ($entries as $name=>$bytes) {
            $regions=[];
            foreach (str_split($bytes,$this->region) as $index=>$part) {
                $digest=hash('sha256',$part);
                $size=strlen($part);
                $prior=$old['entries'][$name][$index]??null;
                if ($prior!==null && $prior['digest']===$digest && $prior['size']===$size) {
                    $regions[]=$prior;
                    continue;
                }
                $hashes=self::hashes($part);
                $full=gzcompress($part,3);
                if ($full===false) throw new \RuntimeException('Compression failed');
                if ($prior===null || $prior['size']!==$size || $this->threshold===0.0) {
                    if ($prior!==null) $this->stats['resets']++;
                    $regions[]=$this->basis($full,$hashes,$digest,$size);
                    continue;
                }
                // Compare against the original basis, not the previous patch.
                $changes='';
                foreach ($hashes as $i=>$h) {
                    if ($h!==$prior['base_hashes'][$i]) {
                        $chunk=substr($part,$i*self::BLOCK,self::BLOCK);
                        $changes.=pack('nN',$i,strlen($chunk)).$chunk;
                    }
                }
                if ($changes==='') {
                    // Reversion to the original bytes needs no data write.
                    $prior['digest']=$digest;
                    $prior['patch']=null;
                    $regions[]=$prior;
                    continue;
                }
                $delta=gzcompress($changes,3);
                if ($delta===false) throw new \RuntimeException('Compression failed');
                // Compare actual compressed candidates, including the same modeled envelope.
                if (strlen($delta)+28 <= $this->threshold*(strlen($full)+28)) {
                    $prior['digest']=$digest;
                    $prior['patch']=$this->put($delta);
                    $regions[]=$prior;
                    $this->stats['patches']++;
                } else {
                    $regions[]=$this->basis($full,$hashes,$digest,$size);
                    $this->stats['resets']++;
                }
            }
            $next['entries'][$name]=$regions;
        }
        if ($this->parent!==null && $old===$next) {
            $this->stats['unchanged']++;
        } else {
            $json=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            $this->stats['max_manifest_bytes']=max($this->stats['max_manifest_bytes'],strlen($json)+28);
            $this->parent=$this->put($json);
        }
        $this->history[]=$this->parent;
        $this->stats['save_get']+=$this->gets;
        $this->stats['save_read_bytes']+=$this->read;
        return $this->parent;
    }

    /** Read the selected manifest and its own objects, never a parent or a local index. */
    public function restore(string $id): array
    {
        $this->gets=$this->read=0;
        $m=json_decode($this->get($id),true,64,JSON_THROW_ON_ERROR);
        $entries=[];
        $cache=[];
        $read=function(string $id,int $bound) use (&$cache):string {
            if (!isset($cache[$id])) {
                $plain=gzuncompress($this->get($id),$bound);
                if ($plain===false) throw new \RuntimeException('Invalid compressed model object');
                $cache[$id]=$plain;
            }
            return $cache[$id];
        };
        $regions=0;
        foreach ($m['entries'] as $name=>$list) {
            $bytes='';
            foreach ($list as $r) {
                $regions++;
                $part=$read($r['basis'],$this->region);
                if (strlen($part)!==$r['size'] || self::hashes($part)!==$r['base_hashes']) throw new \RuntimeException('Bad basis');
                if ($r['patch']!==null) {
                    $delta=$read($r['patch'],$this->region+6*intdiv($this->region,self::BLOCK));
                    $last=-1;
                    for ($offset=0;$offset<strlen($delta);) {
                        if (strlen($delta)-$offset<6) throw new \RuntimeException('Truncated patch header');
                        $h=unpack('nindex/Nsize',substr($delta,$offset,6));
                        $offset+=6;
                        $at=$h['index']*self::BLOCK;
                        if ($h['index']<=$last || $at>=strlen($part) || $h['size']!==min(self::BLOCK,strlen($part)-$at)
                            || $h['size']>strlen($delta)-$offset) throw new \RuntimeException('Bad patch');
                        $part=substr_replace($part,substr($delta,$offset,$h['size']),$at,$h['size']);
                        $offset+=$h['size'];
                        $last=$h['index'];
                    }
                }
                if (!hash_equals($r['digest'],hash('sha256',$part))) throw new \RuntimeException('Region mismatch');
                $bytes.=$part;
            }
            $entries[$name]=$bytes;
        }
        if ($m['mapping']) {
            $small=$entries['@small'];
            unset($entries['@small']);
            foreach ($m['mapping'] as $name=>[$offset,$size]) $entries[$name]=substr($small,$offset,$size);
        }
        ksort($entries,SORT_STRING);
        if ($this->gets>1+2*$regions) throw new \RuntimeException('Unbounded recovery');
        $this->stats['restore_get']+=$this->gets;
        $this->stats['restore_bytes']+=$this->read;
        $this->stats['max_restore_get']=max($this->stats['max_restore_get'],$this->gets);
        $this->stats['last_restore_get']=$this->gets;
        return $entries;
    }

    /** Reachability only: no mutation/GC. 7 latest daily, 4 weekly, 3 monthly samples. */
    public function report(): array
    {
        $keep=[];
        $n=count($this->history);
        foreach (array_merge(range(0,6),[7,14,21,28,30,60,90]) as $age) {
            if ($n-1-$age>=0) $keep[$this->history[$n-1-$age]]=true;
        }
        $reachable=$keep;
        foreach (array_keys($keep) as $id) {
            $m=json_decode(substr($this->raw($id),28),true,64,JSON_THROW_ON_ERROR);
            foreach ($m['entries'] as $list) foreach ($list as $r) {
                $reachable[$r['basis']]=true;
                if ($r['patch']!==null) $reachable[$r['patch']]=true;
            }
        }
        $bytes=0;
        foreach (array_keys($reachable) as $id) $bytes+=$this->sizes[$id];
        return $this->stats+['all_history_bytes'=>array_sum($this->sizes),'retained_sample_bytes'=>$bytes,
            'retained_sample_objects'=>count($reachable),'retained_sample_manifests'=>count($keep)];
    }
}
