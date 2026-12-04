<?php
declare(strict_types=1);

namespace Ramonak\Render;

/**
 * The index of a stylesheet's rules, each with what a page must hold for it to apply: Prastora's index() of subset.mjs,
 * repeated here so that a site's own stylesheet is indexed where the page is built, with no build step (FirstPaint).
 * The result has Prastora's form (format 1: the first comment, the at-rule wrappers, the items in order), so
 * FirstPaint::select() chooses from it as from a core's rules.json.
 *
 * A rule is kept when one of its selectors can match: every element, class, id and attribute the selector names outside
 * :not(), :has(), other functional pseudo-classes and :is()/:where() of more than one selector is on the page. That is
 * always as much as the page uses, never less: states, both colour schemes, every frame and print come with what they
 * style. Attributes set on a page already shown (the saved colour scheme, an opened details) never count as missing.
 */
final class CssIndex
{
    private const SET_LATER = ['data-theme' => true, 'open' => true];
    private const ALWAYS_THERE = ['html' => true, 'body' => true, '*' => true];
    private const GROUPS = '/^@(media|supports|layer|container|scope)\b/i';
    private const LIMIT = 64;
    private const NAME = '/\G-?(?:[_a-zA-Z]|[^\x00-\x7F])(?:[-_a-zA-Z0-9]|[^\x00-\x7F])*/u';

    /** @return array{format:int, head:string, wrappers:list<list<string>>, items:list<array{int,string,?list<list<string>>}>} */
    public static function index(string $css): array
    {
        $head = preg_match('~^/\*![\s\S]*?\*/~', $css, $m) ? $m[0] : '';
        $wrappers = [[]];
        $ids = ['' => 0];
        $items = [];
        $idOf = function (array $chain) use (&$wrappers, &$ids): int {
            $key = implode('|', $chain);
            if (!isset($ids[$key])) {
                $ids[$key] = count($wrappers);
                $wrappers[] = $chain;
            }
            return $ids[$key];
        };
        $walk = function (int $from, int $to, array $chain) use (&$walk, &$items, $idOf, $css): void {
            $i = $from;
            while ($i < $to) {
                while ($i < $to && ctype_space($css[$i])) {
                    $i++;
                }
                if (substr_compare($css, '/*', $i, 2) === 0) {
                    $end = strpos($css, '*/', $i + 2);
                    $i = $end === false ? $to : $end + 2;
                    continue;
                }
                if ($i >= $to) {
                    break;
                }
                $stop = self::readTo($css, $i, '{;}');
                if ($stop >= $to || $css[$stop] === '}') {
                    break;
                }
                $prelude = trim(substr($css, $i, $stop - $i));
                if ($css[$stop] === ';') {
                    $items[] = [$idOf($chain), $prelude . ';', null];
                    $i = $stop + 1;
                    continue;
                }
                $end = self::closing($css, $stop);
                if (preg_match(self::GROUPS, $prelude)) {
                    $walk($stop + 1, $end, [...$chain, $prelude]);
                } else {
                    $items[] = [$idOf($chain), trim(substr($css, $i, $end + 1 - $i)), str_starts_with($prelude, '@') ? null : self::needsOf($prelude)];
                }
                $i = $end + 1;
            }
        };
        $walk(strlen($head), strlen($css), []);
        return ['format' => 1, 'head' => $head, 'wrappers' => $wrappers, 'items' => $items];
    }

    /** What a rule needs: null when it always applies, else its alternatives, any one of which is enough. @return ?list<list<string>> */
    public static function needsOf(string $selectorList): ?array
    {
        $alternatives = [];
        foreach (self::alternativesOf($selectorList) as $set) {
            $atoms = array_keys($set);
            sort($atoms, SORT_STRING);
            if ($atoms === []) {
                return null;
            }
            $alternatives[implode(' ', $atoms)] = $atoms;
        }
        return array_values($alternatives);
    }

    /** @return list<array<string,true>> */
    private static function alternativesOf(string $list): array
    {
        $out = [];
        foreach (self::splitTop($list) as $selector) {
            array_push($out, ...self::needsOfSelector($selector));
        }
        return count($out) > self::LIMIT ? [[]] : $out;
    }

    /** What one selector (no top-level comma) needs on the page: its alternatives, each a set of what must be there. @return list<array<string,true>> */
    private static function needsOfSelector(string $sel): array
    {
        $alts = [[]];
        $add = function (string $atom) use (&$alts): void {
            foreach ($alts as &$a) {
                $a[$atom] = true;
            }
        };
        $i = 0;
        $n = strlen($sel);
        $name = function () use ($sel, &$i): string {
            if (preg_match(self::NAME, $sel, $m, 0, $i)) {
                $i += strlen($m[0]);
                return $m[0];
            }
            return '';
        };
        $compoundStart = true;
        while ($i < $n) {
            $c = $sel[$i];
            if (ctype_space($c) || $c === '>' || $c === '+' || $c === '~') {
                $i++;
                $compoundStart = true;
                continue;
            }
            if ($c === '*') {
                $i++;
                $compoundStart = false;
                continue;
            }
            if ($c === '.' || $c === '#') {
                $i++;
                $add(($c === '.' ? 'c:' : 'i:') . $name());
                $compoundStart = false;
                continue;
            }
            if ($c === '[') {
                $end = self::readTo($sel, $i + 1, ']');
                $inner = substr($sel, $i + 1, $end - $i - 1);
                if (preg_match('/^\s*([-\w]+)\s*(?:([~|^$*]?=)\s*("(?:\\\\.|[^"])*"|\'(?:\\\\.|[^\'])*\'|[^\s\]]+))?/', $inner, $m)) {
                    $attr = strtolower($m[1]);
                    if (!isset(self::SET_LATER[$attr])) {
                        $v = $m[3] ?? null;
                        if ($v !== null && $v !== '' && ($v[0] === '"' || $v[0] === "'")) {
                            $v = substr($v, 1, -1);
                        }
                        $add(($m[2] ?? '') === '=' && $v !== null && $v !== '' && !preg_match('/\si\s*$/', $inner) ? "a:{$attr}={$v}" : "a:{$attr}");
                    }
                }
                $i = $end + 1;
                $compoundStart = false;
                continue;
            }
            if ($c === ':') {
                $pseudoElement = ($sel[$i + 1] ?? '') === ':';
                $i += $pseudoElement ? 2 : 1;
                $fn = strtolower($name());
                if (($sel[$i] ?? '') === '(') {
                    $end = self::readTo($sel, $i + 1, ')');
                    $inner = substr($sel, $i + 1, $end - $i - 1);
                    if (!$pseudoElement && ($fn === 'where' || $fn === 'is')) {
                        $product = [];
                        foreach ($alts as $a) {
                            foreach (self::alternativesOf($inner) as $b) {
                                $product[] = $a + $b;
                            }
                        }
                        if (count($product) <= self::LIMIT) {
                            $alts = $product;
                        }
                    }
                    $i = $end + 1;
                }
                $compoundStart = false;
                continue;
            }
            if ($compoundStart) {
                $tag = strtolower($name());
                if ($tag !== '' && !isset(self::ALWAYS_THERE[$tag])) {
                    $add('t:' . $tag);
                }
                if ($tag === '') {
                    $i++;
                }
                $compoundStart = false;
                continue;
            }
            $i++;
        }
        return $alts;
    }

    /** Splits at commas of depth 0. @return list<string> */
    private static function splitTop(string $s): array
    {
        $out = [];
        $from = 0;
        $n = strlen($s);
        while (true) {
            $at = self::readTo($s, $from, ',');
            $part = trim(substr($s, $from, $at - $from));
            if ($part !== '') {
                $out[] = $part;
            }
            if ($at >= $n) {
                break;
            }
            $from = $at + 1;
        }
        return $out;
    }

    /** Up to (not including) one of the stop characters at depth 0, skipping strings, comments and brackets. */
    private static function readTo(string $s, int $i, string $stops): int
    {
        $depth = 0;
        for ($n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '"' || $c === "'") {
                $i = self::skipString($s, $i);
                continue;
            }
            if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
                $end = strpos($s, '*/', $i + 2);
                $i = $end === false ? $n : $end + 1;
                continue;
            }
            // a stop at depth 0 ends the reading before it could close a bracket, so ')' and ']' end what they close
            if ($depth === 0 && str_contains($stops, $c)) {
                return $i;
            }
            if ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                $depth--;
            }
        }
        return $i;
    }

    private static function skipString(string $s, int $i): int
    {
        $q = $s[$i];
        for ($i++, $n = strlen($s); $i < $n && $s[$i] !== $q; $i++) {
            if ($s[$i] === '\\') {
                $i++;
            }
        }
        return $i;
    }

    /** The brace closing the block that opens at $s[$i] === '{'. */
    private static function closing(string $s, int $i): int
    {
        $depth = 0;
        for ($n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '"' || $c === "'") {
                $i = self::skipString($s, $i);
                continue;
            }
            if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
                $end = strpos($s, '*/', $i + 2);
                $i = $end === false ? $n : $end + 1;
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}' && --$depth === 0) {
                return $i;
            }
        }
        throw new \InvalidArgumentException('unbalanced braces');
    }
}
