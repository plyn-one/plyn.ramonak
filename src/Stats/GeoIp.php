<?php
declare(strict_types=1);

namespace Ramonak\Stats;

/**
 * The country of an address from a database of the MaxMind DB format (such as the free DB-IP Country Lite, which the
 * installation keeps up to date once a month): its search tree walked bit by bit to the record of the address's network.
 * Only what a lookup needs of the format (https://maxmind.github.io/MaxMind-DB/) is read here. The address may be cut
 * (the hosting's log keeps 16 bits of IPv4, 32 of IPv6): its network is still the country's in nearly every case.
 */
final class GeoIp
{
    private const MARKER = "\xAB\xCD\xEFMaxMind.com";
    private int $nodes;
    private int $recordSize;
    private int $nodeBytes;
    private int $treeSize;
    private int $ipv4Start = 0;
    /** @var array<string,string> address => country, for one run */
    private array $seen = [];

    private function __construct(private string $data, array $meta)
    {
        $this->nodes = (int) $meta['node_count'];
        $this->recordSize = (int) $meta['record_size'];
        $this->nodeBytes = intdiv($this->recordSize * 2, 8);
        $this->treeSize = $this->nodes * $this->nodeBytes;
        if ((int) $meta['ip_version'] === 6) {
            // IPv4 lives in the IPv6 tree under ::/96
            $node = 0;
            for ($i = 0; $i < 96 && $node < $this->nodes; $i++) {
                $node = $this->record($node, 0);
            }
            $this->ipv4Start = $node;
        }
    }

    public static function open(string $file): ?self
    {
        $data = $file !== '' && is_readable($file) ? (string) file_get_contents($file) : '';
        $at = $data === '' ? false : strrpos($data, self::MARKER);
        if ($at === false) {
            return null;
        }
        $start = $at + strlen(self::MARKER);
        $reader = new self($data, ['node_count' => 0, 'record_size' => 24, 'ip_version' => 4]);
        [$meta] = $reader->decode($start, $start);
        return is_array($meta) && isset($meta['node_count'], $meta['record_size'], $meta['ip_version'])
            && in_array((int) $meta['record_size'], [24, 28, 32], true) ? new self($data, $meta) : null;
    }

    /** The ISO code of the address's country, or '' when the database has none for it. */
    public function country(string $ip): string
    {
        if (isset($this->seen[$ip])) {
            return $this->seen[$ip];
        }
        $packed = @inet_pton($ip);
        $country = '';
        if ($packed !== false) {
            $node = strlen($packed) === 4 ? $this->ipv4Start : 0;
            $bits = strlen($packed) * 8;
            for ($i = 0; $i < $bits && $node < $this->nodes; $i++) {
                $node = $this->record($node, (ord($packed[$i >> 3]) >> (7 - ($i & 7))) & 1);
            }
            if ($node > $this->nodes) {
                $base = $this->treeSize + 16;
                [$value] = $this->decode($base + $node - $this->nodes - 16, $base);
                $code = is_array($value) ? ($value['country']['iso_code'] ?? $value['registered_country']['iso_code'] ?? '') : '';
                $country = is_string($code) && preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
            }
        }
        if (count($this->seen) > 50000) {
            $this->seen = [];
        }
        return $this->seen[$ip] = $country;
    }

    private function record(int $node, int $side): int
    {
        $at = $node * $this->nodeBytes;
        $b = fn (int $i): int => ord($this->data[$at + $i]);
        return match ($this->recordSize) {
            24 => $side === 0 ? ($b(0) << 16 | $b(1) << 8 | $b(2)) : ($b(3) << 16 | $b(4) << 8 | $b(5)),
            28 => $side === 0 ? (($b(3) & 0xF0) << 20 | $b(0) << 16 | $b(1) << 8 | $b(2)) : (($b(3) & 0x0F) << 24 | $b(4) << 16 | $b(5) << 8 | $b(6)),
            default => $side === 0 ? ($b(0) << 24 | $b(1) << 16 | $b(2) << 8 | $b(3)) : ($b(4) << 24 | $b(5) << 16 | $b(6) << 8 | $b(7)),
        };
    }

    private function int(int $at, int $size): int
    {
        $n = 0;
        for ($i = 0; $i < $size; $i++) {
            $n = $n << 8 | ord($this->data[$at + $i]);
        }
        return $n;
    }

    /** @return array{0:mixed,1:int} the value at $at and the position after it; pointers count from $base */
    private function decode(int $at, int $base): array
    {
        $control = ord($this->data[$at++]);
        $type = $control >> 5;
        if ($type === 1) {
            $size = ($control >> 3) & 3;
            $pointer = match ($size) {
                0 => (($control & 7) << 8) | $this->int($at, 1),
                1 => ((($control & 7) << 16) | $this->int($at, 2)) + 2048,
                2 => ((($control & 7) << 24) | $this->int($at, 3)) + 526336,
                default => $this->int($at, 4),
            };
            return [$this->decode($base + $pointer, $base)[0], $at + $size + 1];
        }
        if ($type === 0) {
            $type = 7 + ord($this->data[$at++]);
        }
        $size = $control & 31;
        if ($size >= 29) {
            $extra = $size - 28;
            $size = [29 => 29, 30 => 285, 31 => 65821][$size] + $this->int($at, $extra);
            $at += $extra;
        }
        switch ($type) {
            case 2:
            case 4:
                return [substr($this->data, $at, $size), $at + $size];
            case 3:
                return [unpack('E', substr($this->data, $at, 8))[1], $at + 8];
            case 15:
                return [unpack('G', substr($this->data, $at, 4))[1], $at + 4];
            case 5:
            case 6:
            case 8:
            case 9:
            case 10:
                // integers wider than PHP's are only in databases' own fields, never a country
                return [$size <= 8 ? $this->int($at, $size) : 0, $at + $size];
            case 7:
                $map = [];
                for ($i = 0; $i < $size; $i++) {
                    [$key, $at] = $this->decode($at, $base);
                    [$map[(string) $key], $at] = $this->decode($at, $base);
                }
                return [$map, $at];
            case 11:
                $list = [];
                for ($i = 0; $i < $size; $i++) {
                    [$list[], $at] = $this->decode($at, $base);
                }
                return [$list, $at];
            case 14:
                return [$size !== 0, $at];
            default:
                throw new \RuntimeException('GeoIp: unknown type ' . $type);
        }
    }
}
