<?php
declare(strict_types=1);

namespace Ramonak\State;

/**
 * Experiment-3 placement. Repository owns encryption, file capture and publication.
 * This class owns a bounded manifest and the reversible region/patch representation.
 * No object writes occur outside the supplied authenticated pack/manifest operations.
 */
final class RegionLayout
{
    private const BLOCK = 16384;
    private const REGION = Repository::PACK;
    private const MAX_ENTRIES = 4096;
    private const MAX_HASHES = 40000;
    private const SMALL = 262144;

    public function __construct(private string $key, private \Closure $put, private \Closure $get,
        private \Closure $commit) {}

    private function digest(string $bytes): string { return hash_hmac('sha256',$bytes,$this->key); }

    private function hashes(string $bytes): array
    {
        return array_map(fn(string $b):string=>$this->digest($b),str_split($bytes,self::BLOCK));
    }

    private static function streamName(mixed $name): bool
    {
        return is_string($name) && (str_starts_with($name,'f:') || str_starts_with($name,'g:'))
            && Repository::name(substr($name,2));
    }

    /** Only authenticated manifests reach here, but enforce all bounds and coverage anyway. */
    public static function validate(array $m): array
    {
        if (($m['format']??null)!==Repository::REGION_FORMAT || !is_array($m['entries']??null)
            || !is_array($m['streams']??null) || count($m['entries'])>self::MAX_ENTRIES
            || count($m['streams'])>self::MAX_ENTRIES || !array_key_exists('parent',$m)
            || ($m['parent']!==null && !Repository::validId($m['parent']))) throw new \RuntimeException('Invalid region manifest');
        $coverage=[];
        $total=0;
        foreach ($m['entries'] as $name=>$e) {
            if (!Repository::name($name) || !is_array($e) || !is_int($e['size']??null)
                || $e['size']<0 || $e['size']>Repository::MAX_STREAM_STATE
                || !is_int($e['offset']??null) || $e['offset']<0 || $e['offset']>Repository::MAX_STREAM_STATE
                || !Repository::validId($e['digest']??null) || !self::streamName($e['stream']??null)
                || !isset($m['streams'][$e['stream']])) throw new \RuntimeException('Invalid region entry');
            $total+=$e['size'];
            if ($total>Repository::MAX_STREAM_STATE) throw new \RuntimeException('State exceeds bounds');
            if (str_starts_with($e['stream'],'f:') && $e['stream']!=='f:'.$name) throw new \RuntimeException('Invalid file stream');
            if (str_starts_with($e['stream'],'g:') && $e['size']>self::SMALL) throw new \RuntimeException('Oversized grouped entry');
            $coverage[$e['stream']][$name]=$e;
        }
        $hashes=0;
        $objects=[];
        foreach ($m['streams'] as $name=>$stream) {
            if (!self::streamName($name) || !isset($coverage[$name]) || !is_array($stream)
                || !is_array($stream['regions']??null) || !array_is_list($stream['regions'])
                || !is_int($stream['size']??null) || $stream['size']<0 || $stream['size']>Repository::MAX_STREAM_STATE
                || count($stream['regions'])!==(int)ceil($stream['size']/self::REGION)) throw new \RuntimeException('Invalid region stream');
            $at=0;
            $entries=$coverage[$name]; ksort($entries,SORT_STRING);
            foreach ($entries as $e) {
                if ($e['offset']!==$at) throw new \RuntimeException('Invalid stream coverage');
                $at+=$e['size'];
            }
            if ($at!==$stream['size']) throw new \RuntimeException('Invalid stream length');
            $remaining=$stream['size'];
            foreach ($stream['regions'] as $r) {
                $size=min(self::REGION,$remaining);
                if (!is_array($r) || ($r['size']??null)!==$size || !Repository::validId($r['digest']??null)
                    || !Repository::validId($r['basis']??null) || !is_array($r['base_hashes']??null)
                    || !array_is_list($r['base_hashes']) || count($r['base_hashes'])!==(int)ceil($size/self::BLOCK)
                    || !array_key_exists('patch',$r) || ($r['patch']!==null && !Repository::validId($r['patch']))) {
                    throw new \RuntimeException('Invalid region descriptor');
                }
                foreach ($r['base_hashes'] as $h) if (!Repository::validId($h)) throw new \RuntimeException('Invalid basis hash');
                $hashes+=count($r['base_hashes']);
                if ($hashes>self::MAX_HASHES) throw new \RuntimeException('Too many region hashes');
                // This layout never shares an object across separate regions within a state.
                foreach ([$r['basis'],$r['patch']] as $id) {
                    if ($id===null) continue;
                    if (isset($objects[$id])) throw new \RuntimeException('Repeated region object');
                    $objects[$id]=true;
                }
                $remaining-=$size;
            }
        }
        return $m;
    }

    public function save(array $sources,array $files,?string $parent,?array $previous,int $threshold): array
    {
        if ($threshold<0 || $threshold>100) throw new \InvalidArgumentException('Invalid region threshold');
        $groups=[];$total=0;$hashCount=0;
        ksort($sources,SORT_STRING);
        foreach ($sources as $name=>$source) {
            $size=$source['size'];
            $group=$files[$name]['group']??null;
            if ($group!==null && (!Repository::name($group) || $size>self::SMALL)) {
                throw new \InvalidArgumentException('Group requires a valid name and file <=256KiB');
            }
            $stream=$group===null?'f:'.$name:'g:'.$group;
            $groups[$stream][$name]=$source;
            $total+=$size;
            if ($size<0 || $total>Repository::MAX_STREAM_STATE) throw new \InvalidArgumentException('State exceeds bounds');
        }
        foreach ($groups as $group) $hashCount+=(int)ceil(array_sum(array_column($group,'size'))/self::BLOCK);
        if ($hashCount>self::MAX_HASHES) throw new \InvalidArgumentException('Too many region hashes');
        ksort($groups,SORT_STRING);
        $old=($previous['format']??null)===Repository::REGION_FORMAT?$previous:['entries'=>[],'streams'=>[]];
        $next=['format'=>Repository::REGION_FORMAT,'parent'=>$parent,'entries'=>[],'streams'=>[]];
        $counts=['new_bases'=>0,'new_patches'=>0,'reused_regions'=>0,'rebased_regions'=>0,'reverted_regions'=>0,'data_objects'=>0];
        foreach ($groups as $stream=>$group) {
            $buffer='';$regions=[];$at=0;
            $flush=function() use (&$buffer,&$regions,$stream,$old,$threshold,&$counts):void {
                if ($buffer==='') return;
                $regions[]=$this->place($buffer,$old['streams'][$stream]['regions'][count($regions)]??null,$threshold,$counts);
                $buffer='';
            };
            foreach ($group as $name=>$source) {
                $hash=hash_init('sha256',HASH_HMAC,$this->key);
                $size=0;
                foreach (($source['chunks'])() as $part) {
                    hash_update($hash,$part);
                    $size+=strlen($part);
                    if ($size>$source['size']) throw new \RuntimeException('Source grew');
                    for ($off=0;$off<strlen($part);) {
                        $n=min(self::REGION-strlen($buffer),strlen($part)-$off);
                        $buffer.=substr($part,$off,$n);$off+=$n;
                        if (strlen($buffer)===self::REGION) $flush();
                    }
                }
                if ($size!==$source['size']) throw new \RuntimeException('Source length changed');
                $next['entries'][$name]=['size'=>$size,'digest'=>hash_final($hash),'stream'=>$stream,'offset'=>$at];
                $at+=$size;
            }
            $flush();
            $next['streams'][$stream]=['size'=>$at,'regions'=>$regions];
        }
        ksort($next['entries'],SORT_STRING);
        self::validate($next);
        $unchanged=$parent!==null && $old['entries']===$next['entries'] && $old['streams']===$next['streams']
            && ($previous['format']??null)===Repository::REGION_FORMAT;
        $id=$unchanged?$parent:($this->commit)($next);
        return ['state'=>$id,'unchanged'=>$unchanged,'logical_bytes'=>$total]+$counts;
    }

    private function place(string $bytes,?array $prior,int $threshold,array &$counts): array
    {
        $size=strlen($bytes);
        $digest=$this->digest($bytes);
        if ($prior!==null && $prior['size']===$size && hash_equals($prior['digest'],$digest)) {
            $counts['reused_regions']++;
            return $prior;
        }
        $hashes=$this->hashes($bytes);
        if ($prior!==null && $prior['size']===$size && $hashes===$prior['base_hashes']) {
            $prior['digest']=$digest;$prior['patch']=null;
            $counts['reverted_regions']++;
            return $prior;
        }
        $full=gzcompress($bytes,3);
        if ($full===false) throw new \RuntimeException('Region compression failed');
        if ($prior!==null && $prior['size']===$size && $threshold>0) {
            $changes='';
            foreach ($hashes as $i=>$h) {
                if (!hash_equals($prior['base_hashes'][$i],$h)) {
                    $part=substr($bytes,$i*self::BLOCK,self::BLOCK);
                    $changes.=pack('nN',$i,strlen($part)).$part;
                }
            }
            $delta=gzcompress($changes,3);
            if ($delta===false) throw new \RuntimeException('Patch compression failed');
            if (100*(strlen($delta)+28)<=$threshold*(strlen($full)+28)) {
                $prior['digest']=$digest;
                $prior['patch']=($this->put)($delta);
                $counts['new_patches']++;$counts['data_objects']++;
                return $prior;
            }
        }
        if ($prior!==null) $counts['rebased_regions']++;
        $counts['new_bases']++;$counts['data_objects']++;
        return ['size'=>$size,'digest'=>$digest,'basis'=>($this->put)($full),'base_hashes'=>$hashes,'patch'=>null];
    }

    private function region(array $r): string
    {
        $part=@gzuncompress(($this->get)($r['basis']),self::REGION);
        if ($part===false || strlen($part)!==$r['size'] || $this->hashes($part)!==$r['base_hashes']) {
            throw new \RuntimeException('Invalid region basis');
        }
        if ($r['patch']!==null) {
            $delta=@gzuncompress(($this->get)($r['patch']),self::REGION+6*intdiv(self::REGION,self::BLOCK));
            if ($delta===false || $delta==='') throw new \RuntimeException('Invalid region patch');
            $last=-1;
            for ($offset=0;$offset<strlen($delta);) {
                if (strlen($delta)-$offset<6) throw new \RuntimeException('Truncated patch header');
                $h=unpack('nindex/Nsize',substr($delta,$offset,6));$offset+=6;
                $at=$h['index']*self::BLOCK;
                if ($h['index']<=$last || $at>=strlen($part) || $h['size']!==min(self::BLOCK,strlen($part)-$at)
                    || $h['size']>strlen($delta)-$offset) throw new \RuntimeException('Invalid patch range');
                $part=substr_replace($part,substr($delta,$offset,$h['size']),$at,$h['size']);
                $offset+=$h['size'];$last=$h['index'];
            }
        }
        if (!hash_equals($r['digest'],$this->digest($part))) throw new \RuntimeException('Region integrity mismatch');
        return $part;
    }

    /** Each basis and patch is read once. Scatter slices directly to file-relative offsets. */
    public function writes(array $m): \Generator
    {
        $groups=[];
        foreach ($m['entries'] as $name=>$e) $groups[$e['stream']][$name]=$e;
        foreach ($m['streams'] as $stream=>$description) {
            $entries=$groups[$stream];ksort($entries,SORT_STRING);
            $names=array_keys($entries);$i=0;$at=0;
            foreach ($description['regions'] as $r) {
                $part=$this->region($r);
                $end=$at+strlen($part);
                while ($i<count($names)) {
                    $name=$names[$i];$e=$entries[$name];$stop=$e['offset']+$e['size'];
                    if ($stop<=$at) { $i++;continue; }
                    if ($e['offset']>=$end) break;
                    $from=max($at,$e['offset']);$to=min($end,$stop);
                    if ($to>$from) yield [$name,$from-$e['offset'],substr($part,$from-$at,$to-$from)];
                    if ($stop>$end) break;
                    $i++;
                }
                $at=$end;
            }
        }
    }
}
