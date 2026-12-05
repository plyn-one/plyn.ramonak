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
 *
 * The site's own styles take the same way: a <style data-ramonak-subset> of the page keeps only the rules the page can use
 * (indexed here by CssIndex, no build step), and the whole of it is written once under _ramonak/css/ of the document root
 * by its hash and linked for print beside it, so what a script adds later (a video's frame) is styled once full.js lets
 * it in. Without the core's link of a page, or a document root to write to, the style stays whole. Both are looked for in
 * the page's head only: the template's, never what a page's content holds (Csp trusts the styles of the head).
 */
final class FirstPaint
{
    /** @var array<string,array{mtime:int, index:array<string,mixed>}> */
    private static array $indexes = [];

    public function __construct(private string $publicDir) {}

    public function rewrite(string $html): string
    {
        // only the page's head is read for what to make inline: it is the template's, while what the content of a page
        // holds is in its body and must not choose styles the page trusts (Csp)
        $head = stripos($html, '</head>');
        if ($head === false || !preg_match('~<link\b[^>]*\bdata-prastora-inline\b[^>]*>~i', substr($html, 0, $head), $m, PREG_OFFSET_CAPTURE)) {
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
        $atoms = self::atoms($html);
        $css = self::select($index, $atoms);
        if (stripos($css, '</style') !== false) {
            return $html;
        }
        $html = substr($html, 0, $end) . '<script src="' . $script . '" defer></script>' . substr($html, $end);
        $html = substr($html, 0, $at) . '<style data-prastora-core>' . $css . '</style>'
            . '<link rel="stylesheet" href="' . $href . '" media="print" data-prastora-full>' . substr($html, $at + strlen($tag));
        return $this->siteStyles($html, $atoms);
    }

    /** Each <style data-ramonak-subset> of the page: the rules the page can use, the whole linked for print beside it. @param array<string,true> $atoms */
    private function siteStyles(string $html, array $atoms): string
    {
        $head = stripos($html, '</head>');
        if ($head === false) {
            return $html;
        }
        return $this->siteStylesOfHead(substr($html, 0, $head), $atoms) . substr($html, $head);
    }

    /** @param array<string,true> $atoms */
    private function siteStylesOfHead(string $html, array $atoms): string
    {
        return (string) preg_replace_callback('~<style\b([^>]*)\bdata-ramonak-subset\b([^>]*)>(.*?)</style>~is', function (array $m) use ($atoms): string {
            $whole = $m[3];
            $href = $this->written($whole);
            if ($href === null) {
                return $m[0];
            }
            try {
                $index = self::$siteIndexes[$href] ??= CssIndex::index($whole);
            } catch (\InvalidArgumentException) {
                return $m[0];
            }
            $attributes = trim(preg_replace('/\s+/', ' ', $m[1] . $m[2]) ?? '');
            return '<style' . ($attributes !== '' ? ' ' . $attributes : '') . ' data-ramonak-site>' . self::select($index, $atoms) . '</style>'
                . '<link rel="stylesheet" href="' . $href . '" media="print" data-prastora-full>';
        }, $html);
    }

    /** @var array<string,array<string,mixed>> the index of a site's stylesheet, by the address of its whole */
    private static array $siteIndexes = [];

    /** The address of the whole stylesheet under _ramonak/css/ of the document root, written once by its hash; null when it cannot be. */
    private function written(string $css): ?string
    {
        $href = '/_ramonak/css/' . substr(hash('sha256', $css), 0, 20) . '.css';
        $file = rtrim($this->publicDir, '/') . $href;
        if (!is_file($file)) {
            if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0755, true) && !is_dir(dirname($file))) {
                return null;
            }
            $tmp = $file . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $css) === false || !@rename($tmp, $file)) {
                @unlink($tmp);
                return null;
            }
            @chmod($file, 0644);
        }
        return $href;
    }

    /** The layout of the page's Prastora core, the one its template marks data-prastora-inline (Media\Layout); null without one. */
    public function layout(string $html): ?\Ramonak\Media\Layout
    {
        $head = stripos($html, '</head>');
        if ($head === false || !preg_match('~<link\b[^>]*\bdata-prastora-inline\b[^>]*>~i', substr($html, 0, $head), $m) || !preg_match('~\bhref\s*=\s*"(/(?!/)[A-Za-z0-9_./-]+\.min\.css)"~i', $m[0], $h)
            || str_contains($h[1], '..')) {
            return null;
        }
        return \Ramonak\Media\Layout::ofCore(rtrim($this->publicDir, '/') . $h[1]);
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
