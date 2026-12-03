<?php
declare(strict_types=1);

namespace Ramonak\Render;

/**
 * A page's first paint without waiting for its Prastora core (Prastora CONNECT.md, "First paint without waiting for the
 * core"). A template marks the link of its core with data-prastora-inline; the page then holds, in its place, the core's
 * rules it can use, chosen from the index Prastora writes beside the core (core*.rules.json), and links the whole core
 * for print, which Prastora's full.js lets into the screen once it has arrived. The choice is Prastora's select() of
 * subset.mjs, repeated here: a rule is kept when everything one of its alternatives names is on the page. Without the
 * index or full.js beside the core the link stays as it is.
 */
final class FirstPaint
{
    /** @var array<string,array{mtime:int, index:array<string,mixed>}> */
    private static array $indexes = [];

    public function __construct(private string $publicDir) {}

    public function rewrite(string $html): string
    {
        if (!preg_match('~<link\b[^>]*\bdata-prastora-inline\b[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        [$tag, $at] = $m[0];
        if (!preg_match('~\bhref\s*=\s*"([^"]+)"~i', $tag, $h) || !preg_match('~^/(?!/)[A-Za-z0-9_./-]+\.min\.css$~', $h[1]) || str_contains($h[1], '..')) {
            return $html;
        }
        $href = $h[1];
        $root = rtrim($this->publicDir, '/');
        // the whole core comes in for the screen only by Prastora's full.js beside it: without it the link stays
        $script = dirname($href) . '/full.js';
        $index = is_file($root . $script) ? $this->index($root . substr($href, 0, -strlen('.min.css')) . '.rules.json') : null;
        $end = strripos($html, '</body>');
        if ($index === null || $end === false) {
            return $html;
        }
        $css = self::select($index, self::atoms($html));
        if (stripos($css, '</style') !== false) {
            return $html;
        }
        $html = substr($html, 0, $end) . '<script src="' . $script . '" defer></script>' . substr($html, $end);
        return substr($html, 0, $at) . '<style data-prastora-core>' . $css . '</style>'
            . '<link rel="stylesheet" href="' . $href . '" media="print" data-prastora-full>' . substr($html, $at + strlen($tag));
    }

    /** @return array<string,mixed>|null */
    private function index(string $file): ?array
    {
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return null;
        }
        if ((self::$indexes[$file]['mtime'] ?? null) !== $mtime) {
            $index = json_decode((string) file_get_contents($file), true);
            if (!is_array($index) || ($index['format'] ?? null) !== 1) {
                return null;
            }
            self::$indexes[$file] = ['mtime' => $mtime, 'index' => $index];
        }
        return self::$indexes[$file]['index'];
    }

    /** What a page holds, as Prastora's atoms(): t:tag, a:attr, a:attr=value, c:class, i:id. @return array<string,true> */
    public static function atoms(string $html): array
    {
        $doc = new \DOMDocument();
        $old = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        $out = [];
        foreach ($doc->getElementsByTagName('*') as $e) {
            $out['t:' . strtolower($e->localName)] = true;
            foreach ($e->attributes as $a) {
                $name = strtolower($a->name);
                $out['a:' . $name] = true;
                $out['a:' . $name . '=' . $a->value] = true;
                if ($name === 'class') {
                    foreach (preg_split('/\s+/', trim($a->value)) ?: [] as $c) {
                        if ($c !== '') {
                            $out['c:' . $c] = true;
                        }
                    }
                } elseif ($name === 'id' && $a->value !== '') {
                    $out['i:' . $a->value] = true;
                }
            }
        }
        return $out;
    }

    /** The rules of the index this page can use, in the core's order, as Prastora's select(). @param array<string,true> $have */
    public static function select(array $index, array $have): string
    {
        $out = (string) $index['head'];
        $open = [];
        foreach ($index['items'] as [$w, $css, $need]) {
            if ($need !== null) {
                $kept = false;
                foreach ($need as $alternative) {
                    $all = true;
                    foreach ($alternative as $atom) {
                        if (!isset($have[$atom])) {
                            $all = false;
                            break;
                        }
                    }
                    if ($all) {
                        $kept = true;
                        break;
                    }
                }
                if (!$kept) {
                    continue;
                }
            }
            $chain = $index['wrappers'][$w];
            $same = 0;
            while ($same < count($open) && $same < count($chain) && $open[$same] === $chain[$same]) {
                $same++;
            }
            $out .= str_repeat('}', count($open) - $same);
            foreach (array_slice($chain, $same) as $prelude) {
                $out .= $prelude . '{';
            }
            $open = $chain;
            $out .= $css;
        }
        return $out . str_repeat('}', count($open)) . "\n";
    }
}
