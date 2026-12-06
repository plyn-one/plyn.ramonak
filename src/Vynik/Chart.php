<?php
declare(strict_types=1);

namespace Ramonak\Vynik;

/**
 * Charts of vynik drawn on the server as SVG in the page: no script, so the page's policy allows none. Each bar carries its
 * figures in a title, which a browser shows on hover and a screen reader reads.
 */
final class Chart
{
    /**
     * Columns of a series, with a second figure marked on them (leads), the axis labelled at its ends and every so often.
     * @param list<array{label:string,value:int,mark?:int,title:string}> $points
     */
    public static function bars(array $points, string $caption): string
    {
        $w = 720;
        $h = 180;
        $top = 14;
        $bottom = 22;
        $left = 34;
        $n = max(1, count($points));
        $max = max(1, ...array_map(fn ($p) => $p['value'], $points ?: [['value' => 1]]));
        $step = ($w - $left) / $n;
        $bar = max(1.0, $step * 0.72);
        $e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . $e($caption) . '" xmlns="http://www.w3.org/2000/svg">';
        $base = $h - $bottom;
        $svg .= '<line class="axis" x1="' . $left . '" y1="' . $base . '" x2="' . $w . '" y2="' . $base . '"/>';
        $svg .= '<line class="grid" x1="' . $left . '" y1="' . $top . '" x2="' . $w . '" y2="' . $top . '"/>';
        $svg .= '<text class="tick" x="' . ($left - 6) . '" y="' . ($top + 4) . '" text-anchor="end">' . $max . '</text>';
        $svg .= '<text class="tick" x="' . ($left - 6) . '" y="' . ($base + 4) . '" text-anchor="end">0</text>';
        $every = max(1, (int) ceil($n / 8));
        foreach ($points as $i => $p) {
            $x = $left + $i * $step + ($step - $bar) / 2;
            $height = ($base - $top) * $p['value'] / $max;
            $svg .= '<g><title>' . $e($p['title']) . '</title>'
                . '<rect class="bar" x="' . round($x, 1) . '" y="' . round($base - $height, 1) . '" width="' . round($bar, 1) . '" height="' . round(max($height, 0), 1) . '"/>';
            if (($p['mark'] ?? 0) > 0) {
                $svg .= '<circle class="mark" cx="' . round($x + $bar / 2, 1) . '" cy="' . round($base - $height - 6, 1) . '" r="4"/>';
            }
            $svg .= '<rect class="hit" x="' . round($left + $i * $step, 1) . '" y="' . $top . '" width="' . round($step, 1) . '" height="' . ($base - $top) . '"/></g>';
            // counted from the last, so the latest is always labelled and no two labels meet
            if (($n - 1 - $i) % $every === 0) {
                $svg .= '<text class="tick" x="' . round($x + $bar / 2, 1) . '" y="' . ($h - 6) . '" text-anchor="middle">' . $e($p['label']) . '</text>';
            }
        }
        return $svg . '</svg>';
    }
}
