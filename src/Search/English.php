<?php
declare(strict_types=1);

namespace Ramonak\Search;

/**
 * English words to their stems by the first step of the Porter2 algorithm (snowballstem.org/algorithms/english/stemmer.html):
 * the possessive, plurals, -ed and -ing, and a final y after a consonant. Enough for the forms of a word to meet; the
 * derivational steps (-ational, -ization) are left out, as they join words a reader keeps apart.
 */
final class English
{
    public static function stem(string $word): string
    {
        $w = strtolower($word);
        if (strlen($w) < 3) {
            return $w;
        }
        $w = (string) preg_replace("~'s?'?$~", '', $w);
        // plurals
        if (str_ends_with($w, 'sses')) {
            $w = substr($w, 0, -2);
        } elseif (preg_match('~(ied|ies)$~', $w)) {
            $w = substr($w, 0, strlen($w) > 4 ? -2 : -1);
        } elseif (str_ends_with($w, 's') && !preg_match('~(us|ss)$~', $w) && preg_match('~[aeiouy].~', substr($w, 0, -2))) {
            $w = substr($w, 0, -1);
        }
        // -ed, -ing, when what stays has a vowel
        if (preg_match('~^(.*?)(eed|eedly)$~', $w, $m)) {
            $w = $m[1] . 'ee';
        } elseif (preg_match('~^(.*[aeiouy].*?)(ed|edly|ing|ingly)$~', $w, $m)) {
            $w = $m[1];
            if (preg_match('~(at|bl|iz)$~', $w)) {
                $w .= 'e';
            } elseif (preg_match('~(bb|dd|ff|gg|mm|nn|pp|rr|tt)$~', $w)) {
                $w = substr($w, 0, -1);
            }
        }
        // a final y after a consonant that is not the first letter
        if (preg_match('~^(.+[^aeiouy])[yY]$~', $w, $m) && strlen($m[1]) > 1) {
            $w = $m[1] . 'i';
        }
        return $w;
    }
}
