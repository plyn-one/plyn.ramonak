<?php
declare(strict_types=1);

namespace Ramonak\Media;

/**
 * The width a picture takes in a page laid out with Prastora, as the sizes of its img: from the frames the core declares
 * in its first comment (Prastora CONNECT.md: the frames, each with the windows it holds, its units, columns, how its
 * canvas follows the window, its gutter and the gap of its columns) and the columns the picture's blocks take in each
 * frame (data-x, data-xp on portrait, data-xw on wide, nested canvases each of the width their block has). It is the
 * width of the block, never less than the picture shows at; a picture narrower than its block still gets no copy too
 * small. A browser that knows the width a lazy picture has once laid out (sizes="auto") takes that instead.
 */
final class Layout
{
    /** @var array<string,self|null> */
    private static array $cores = [];

    /** @param list<array{name:string, from:float, units:float, cols:int, grow:mixed, gutter:float, gap:float}> $frames */
    public function __construct(private array $frames) {}

    /** The layout a core declares in its first comment ("frames (rem of the window): [...]"); null when it declares none. */
    public static function ofCore(string $file): ?self
    {
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return null;
        }
        $key = $file . '@' . $mtime;
        if (!array_key_exists($key, self::$cores)) {
            $head = (string) @file_get_contents($file, false, null, 0, 4096);
            $frames = preg_match('~^/\*![\s\S]*?frames[^:]*:\s*(\[.*?\])\s*\*/~', $head, $m) ? json_decode($m[1], true) : null;
            self::$cores[$key] = is_array($frames) && $frames !== [] ? self::fromFrames($frames) : null;
        }
        return self::$cores[$key];
    }

    /** @param list<array<string,mixed>> $frames */
    public static function fromFrames(array $frames): ?self
    {
        $out = [];
        foreach ($frames as $f) {
            if (!isset($f['name'], $f['units'], $f['cols']) || (float) $f['units'] <= 0 || (int) $f['cols'] < 1) {
                return null;
            }
            // a core that does not say its gutter and gap has Prastora's: 1rem on portrait, 2rem elsewhere; 1.5rem between columns
            $out[] = ['name' => (string) $f['name'], 'from' => (float) ($f['from'] ?? 0), 'units' => (float) $f['units'], 'cols' => (int) $f['cols'],
                'grow' => $f['grow'] ?? 'pure', 'gutter' => (float) ($f['gutter'] ?? ($f['name'] === 'portrait' ? 1 : 2)), 'gap' => (float) ($f['gap'] ?? 1.5)];
        }
        usort($out, fn ($a, $b) => $b['from'] <=> $a['from']);
        return new self($out);
    }

    /**
     * The sizes of a picture whose blocks, from the outermost canvas in, take these columns.
     * @param list<array{x:?string, xp:?string, xw:?string}> $chain
     */
    public function sizes(array $chain): string
    {
        $parts = [];
        foreach ($this->frames as $f) {
            $width = $f['units'] - 2 * $f['gutter'];
            foreach ($chain as $block) {
                $span = match ($f['name']) {
                    'portrait' => $block['xp'] ?? null,
                    'wide' => $block['xw'] ?? $block['x'] ?? null,
                    default => $block['x'] ?? null,
                };
                $n = $f['cols'];
                if ($span !== null && preg_match('/^(\d+)-(\d+)$/', $span, $m) && (int) $m[1] >= 1 && (int) $m[2] >= (int) $m[1]) {
                    $n = min($f['cols'], (int) $m[2]) - (int) $m[1] + 1;
                }
                if ($n < 1) {
                    $n = $f['cols'];
                }
                $column = ($width - ($f['cols'] - 1) * $f['gap']) / $f['cols'];
                $width = $n * $column + ($n - 1) * $f['gap'];
            }
            $length = $this->length($f, max(0.0, $width));
            $parts[] = $f['from'] > 0 ? '(min-width: ' . self::number($f['from']) . 'rem) ' . $length : $length;
        }
        return implode(', ', $parts);
    }

    /** A width in rem of the canvas as a length of the window, by how the frame's canvas follows the window. @param array<string,mixed> $f */
    private function length(array $f, float $width): string
    {
        $per = $width / $f['units'];
        $grow = $f['grow'];
        return match (true) {
            is_array($grow) && isset($grow['share']) => self::number(100 * $per * (float) $grow['share']) . 'vw',
            is_array($grow) && isset($grow['cap']) => 'min(' . self::number(100 * $per) . 'vw, ' . self::number($per * (float) $grow['cap']) . 'rem)',
            is_array($grow) && isset($grow['slow']) => 'calc(' . self::number($per * $f['from'] * (1 - (float) $grow['slow'])) . 'rem + '
                . self::number(100 * $per * (float) $grow['slow']) . 'vw)',
            default => self::number(100 * $per) . 'vw',
        };
    }

    private static function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /**
     * For each img of a page, in the order of the page, the columns its blocks take from the outermost canvas in; an img
     * in no canvas has none (null). @return array<string, list<?list<array{x:?string, xp:?string, xw:?string}>>> by src
     */
    public static function blocks(string $html): array
    {
        $doc = new \DOMDocument();
        $old = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        $out = [];
        foreach ($doc->getElementsByTagName('img') as $img) {
            $chain = [];
            for ($e = $img; $e instanceof \DOMElement; $e = $e->parentNode) {
                $parent = $e->parentNode;
                if ($parent instanceof \DOMElement && $parent->getAttribute('data-l') === 'canvas') {
                    array_unshift($chain, ['x' => $e->getAttribute('data-x') ?: null, 'xp' => $e->getAttribute('data-xp') ?: null, 'xw' => $e->getAttribute('data-xw') ?: null]);
                }
            }
            $out[$img->getAttribute('src')][] = $chain === [] ? null : $chain;
        }
        return $out;
    }
}
