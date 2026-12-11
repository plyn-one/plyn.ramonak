<?php
declare(strict_types=1);

namespace Ramonak\Media;

use Ramonak\OperationError;

/** Static SVG artwork for public media, validated rather than rasterized or silently rewritten. */
final class Svg
{
    private const NS = 'http://www.w3.org/2000/svg';
    private const XLINK = 'http://www.w3.org/1999/xlink';
    private const XML = 'http://www.w3.org/XML/1998/namespace';
    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'path', 'rect', 'circle', 'ellipse', 'line',
        'polyline', 'polygon', 'linearGradient', 'radialGradient', 'stop', 'clipPath',
        'mask', 'pattern', 'marker', 'text', 'tspan', 'title', 'desc',
    ];
    private const GEOMETRY = [
        'id', 'class', 'version', 'viewBox', 'preserveAspectRatio', 'x', 'y', 'x1', 'x2',
        'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'd', 'points',
        'pathLength', 'transform', 'gradientUnits', 'gradientTransform', 'spreadMethod',
        'fx', 'fy', 'fr', 'offset', 'clipPathUnits', 'maskUnits', 'maskContentUnits',
        'patternUnits', 'patternContentUnits', 'patternTransform', 'markerUnits',
        'markerWidth', 'markerHeight', 'refX', 'refY', 'orient', 'dx', 'dy', 'rotate',
        'textLength', 'lengthAdjust', 'role', 'aria-label', 'aria-hidden',
    ];
    private const PAINT = [
        'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-opacity',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray',
        'stroke-dashoffset', 'opacity', 'color', 'stop-color', 'stop-opacity',
        'clip-path', 'clip-rule', 'mask', 'marker-start', 'marker-mid', 'marker-end',
        'display', 'visibility', 'overflow', 'vector-effect', 'paint-order',
        'shape-rendering', 'text-rendering', 'font-family', 'font-size', 'font-weight',
        'font-style', 'text-anchor', 'dominant-baseline', 'alignment-baseline',
        'letter-spacing', 'word-spacing', 'white-space',
    ];
    private const REFERENCE = ['use', 'linearGradient', 'radialGradient', 'pattern'];

    /** @return array{0:?int,1:?int} dimensions, or the viewBox ratio if dimensions are not fixed */
    public static function validate(string $bytes): array
    {
        if (!class_exists(\DOMDocument::class)) {
            throw new OperationError('media_svg_unavailable', 'SVG validation requires the PHP DOM extension', 503);
        }
        if (strlen($bytes) > 2 * 1024 * 1024 || !mb_check_encoding($bytes, 'UTF-8')
            || str_contains($bytes, "\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $bytes)) {
            self::refuse();
        }
        if (preg_match('/\A(?:\xEF\xBB\xBF)?\s*<\?xml\b[^?]*\bencoding\s*=\s*(["\x27])([^"\x27]+)\1/i', $bytes, $m)
            && strtolower($m[2]) !== 'utf-8') {
            self::refuse();
        }
        $dom = new \DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        if (!@$dom->loadXML($bytes, LIBXML_NONET) || $dom->doctype !== null
            || $dom->documentElement?->localName !== 'svg' || $dom->documentElement->namespaceURI !== self::NS) {
            self::refuse();
        }
        $ids = $refs = [];
        $count = 0;
        self::walk($dom, 0, $count, $ids, $refs);
        foreach ($refs as [$ref, $use]) {
            if (!isset($ids[$ref]) || ($use && !in_array($ids[$ref], ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon'], true))) {
                self::refuse();
            }
        }
        $root = $dom->documentElement;
        $w = self::dimension($root->getAttribute('width'));
        $h = self::dimension($root->getAttribute('height'));
        if ($w === null || $h === null) {
            $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
            if (count($box) === 4 && is_numeric($box[2]) && is_numeric($box[3])) {
                $bw = (float) $box[2]; $bh = (float) $box[3];
                if (is_finite($bw) && is_finite($bh) && $bw > 0 && $bh > 0) {
                    $ratio = $bw / $bh;
                    $w ??= self::rounded($h === null ? $bw : $h * $ratio);
                    $h ??= self::rounded($w === null ? $bh : $w / $ratio);
                }
            }
        }
        return $w !== null && $h !== null ? [$w, $h] : [null, null];
    }

    private static function dimension(string $value): ?int
    {
        return preg_match('/^(\d+(?:\.\d+)?|\.\d+)(?:px)?$/D', $value, $m) ? self::rounded((float) $m[1]) : null;
    }

    private static function rounded(float $value): ?int
    {
        return is_finite($value) && $value >= 0.5 && $value <= 1000000 ? (int) round($value) : null;
    }

    private static function walk(\DOMNode $node, int $depth, int &$count, array &$ids, array &$refs): void
    {
        if (++$count > 30000 || $depth > 64) {
            self::refuse();
        }
        if ($node instanceof \DOMElement) {
            if ($node->namespaceURI !== self::NS || !in_array($node->localName, self::ELEMENTS, true)) {
                self::refuse();
            }
            foreach ($node->attributes as $a) {
                $name = $a->localName;
                $value = $a->value;
                if ($a->namespaceURI === self::XML && in_array($name, ['lang', 'space'], true)) {
                    continue;
                }
                if (($a->namespaceURI === self::XLINK || $a->namespaceURI === null) && $name === 'href'
                    && in_array($node->localName, self::REFERENCE, true)) {
                    $refs[] = [self::fragment($value), $node->localName === 'use'];
                    continue;
                }
                if ($a->namespaceURI !== null) {
                    self::refuse();
                }
                if ($name === 'style') {
                    foreach (explode(';', $value) as $rule) {
                        if (trim($rule) === '') continue;
                        $pair = explode(':', $rule, 2);
                        if (count($pair) !== 2 || !in_array(trim($pair[0]), self::PAINT, true)) self::refuse();
                        self::paint(trim($pair[1]), $refs);
                    }
                } elseif (in_array($name, self::PAINT, true)) {
                    self::paint($value, $refs);
                } elseif (in_array($name, self::GEOMETRY, true)) {
                    if ($name === 'id') {
                        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]*$/D', $value) || isset($ids[$value])) self::refuse();
                        $ids[$value] = $node->localName;
                    }
                } else {
                    self::refuse();
                }
            }
        } elseif (!in_array($node->nodeType, [XML_DOCUMENT_NODE, XML_TEXT_NODE, XML_CDATA_SECTION_NODE, XML_COMMENT_NODE], true)) {
            self::refuse();
        }
        foreach ($node->childNodes as $child) {
            self::walk($child, $depth + 1, $count, $ids, $refs);
        }
    }

    private static function fragment(string $value): string
    {
        if (!preg_match('/^#([A-Za-z_][A-Za-z0-9_.:-]*)$/D', $value, $m)) self::refuse();
        return $m[1];
    }

    private static function paint(string $value, array &$refs): void
    {
        if (preg_match('/^url\(\s*(#[A-Za-z_][A-Za-z0-9_.:-]*)\s*\)$/D', $value, $m)) {
            $refs[] = [self::fragment($m[1]), false];
            return;
        }
        // No CSS escapes, comments, at-rules, URL functions or arbitrary functions.
        if (!preg_match('/^[\p{L}\p{N}\s#.,%+\-"\x27()]+$/uD', $value)
            || preg_match('/\b(?!rgb\(|rgba\(|hsl\(|hsla\()[a-zA-Z][a-zA-Z0-9-]*\s*\(/i', $value)) {
            self::refuse();
        }
    }

    private static function refuse(): never
    {
        throw new OperationError('media_svg_unsafe', 'Expected a static UTF-8 SVG with local artwork and no active or external content', 422);
    }
}
