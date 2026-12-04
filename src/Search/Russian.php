<?php
declare(strict_types=1);

namespace Ramonak\Search;

/**
 * Russian words to their stems by the Snowball algorithm for Russian (snowballstem.org/algorithms/russian/stemmer.html):
 * the endings of gerunds, reflexives, adjectives with participles, verbs and nouns are cut within RV, the part after the
 * first vowel, then и, the derivational ость within R2, and нн, the superlative and ь.
 */
final class Russian
{
    private const GERUND = [['в', 'вши', 'вшись'], ['ив', 'ивши', 'ившись', 'ыв', 'ывши', 'ывшись']];
    private const REFLEXIVE = ['ся', 'сь'];
    private const ADJECTIVE = ['ее', 'ие', 'ые', 'ое', 'ими', 'ыми', 'ей', 'ий', 'ый', 'ой', 'ем', 'им', 'ым', 'ом', 'его', 'ого', 'ему', 'ому', 'их',
        'ых', 'ую', 'юю', 'ая', 'яя', 'ою', 'ею'];
    private const PARTICIPLE = [['ем', 'нн', 'вш', 'ющ', 'щ'], ['ивш', 'ывш', 'ующ']];
    private const VERB = [['ла', 'на', 'ете', 'йте', 'ли', 'й', 'л', 'ем', 'н', 'ло', 'но', 'ет', 'ют', 'ны', 'ть', 'ешь', 'нно'],
        ['ила', 'ыла', 'ена', 'ейте', 'уйте', 'ите', 'или', 'ыли', 'ей', 'уй', 'ил', 'ыл', 'им', 'ым', 'ен', 'ило', 'ыло', 'ено', 'ят', 'ует', 'уют', 'ит',
            'ыт', 'ены', 'ить', 'ыть', 'ишь', 'ую', 'ю']];
    private const NOUN = ['а', 'ев', 'ов', 'ие', 'ье', 'е', 'иями', 'ями', 'ами', 'еи', 'ии', 'и', 'ией', 'ей', 'ой', 'ий', 'й', 'иям', 'ям', 'ием', 'ем',
        'ам', 'ом', 'о', 'у', 'ах', 'иях', 'ях', 'ы', 'ь', 'ию', 'ью', 'ю', 'ия', 'ья', 'я'];

    public static function stem(string $word): string
    {
        $word = str_replace('ё', 'е', mb_strtolower($word));
        $chars = mb_str_split($word);
        $n = count($chars);
        $rv = $n;
        foreach ($chars as $i => $c) {
            if (self::vowel($c)) {
                $rv = $i + 1;
                break;
            }
        }
        $r2 = self::region($chars, self::region($chars, 0));
        $head = mb_substr($word, 0, $rv);
        $rest = mb_substr($word, $rv);
        // step 1
        $cut = self::cut($rest, self::GERUND);
        if ($cut !== null) {
            $rest = $cut;
        } else {
            $rest = self::strip($rest, self::REFLEXIVE) ?? $rest;
            $rest = self::adjectival($rest) ?? self::cut($rest, self::VERB) ?? self::strip($rest, self::NOUN) ?? $rest;
        }
        // step 2
        if (str_ends_with($rest, 'и')) {
            $rest = mb_substr($rest, 0, -1);
        }
        // step 3: a derivational ending wholly within R2
        foreach (['ость', 'ост'] as $e) {
            if (str_ends_with($rest, $e) && $rv + mb_strlen($rest) - mb_strlen($e) >= $r2) {
                $rest = mb_substr($rest, 0, -mb_strlen($e));
                break;
            }
        }
        // step 4
        if (str_ends_with($rest, 'нн')) {
            $rest = mb_substr($rest, 0, -1);
        } elseif (($superlative = self::strip($rest, ['ейше', 'ейш'])) !== null) {
            $rest = str_ends_with($superlative, 'нн') ? mb_substr($superlative, 0, -1) : $superlative;
        } elseif (str_ends_with($rest, 'ь')) {
            $rest = mb_substr($rest, 0, -1);
        }
        return $head . $rest;
    }

    private static function vowel(string $c): bool
    {
        return str_contains('аеиоуыэюя', $c);
    }

    /** The start of the region after the first non-vowel that follows a vowel, from $from on (R1 from 0, R2 from R1). */
    private static function region(array $chars, int $from): int
    {
        for ($i = $from + 1, $n = count($chars); $i < $n; $i++) {
            if (!self::vowel($chars[$i]) && self::vowel($chars[$i - 1])) {
                return $i + 1;
            }
        }
        return count($chars);
    }

    /** The word without the longest of these endings, or null when it has none of them. */
    private static function strip(string $s, array $endings): ?string
    {
        $best = null;
        foreach ($endings as $e) {
            if (str_ends_with($s, $e) && ($best === null || mb_strlen($e) > mb_strlen($best))) {
                $best = $e;
            }
        }
        return $best === null ? null : mb_substr($s, 0, -mb_strlen($best));
    }

    /**
     * The word without the longest ending of two groups, or null: an ending of the first group only after а or я, which
     * stays; when the longest ending fails that, nothing is cut (as Snowball's among).
     */
    private static function cut(string $s, array $groups): ?string
    {
        $best = null;
        $first = false;
        foreach ($groups as $g => $endings) {
            foreach ($endings as $e) {
                if (str_ends_with($s, $e) && ($best === null || mb_strlen($e) > mb_strlen($best))) {
                    [$best, $first] = [$e, $g === 0];
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $left = mb_substr($s, 0, -mb_strlen($best));
        return !$first || str_ends_with($left, 'а') || str_ends_with($left, 'я') ? $left : null;
    }

    /** An adjective's ending, with a participle's before it if there is one; null when the word has no adjective's ending. */
    private static function adjectival(string $s): ?string
    {
        $left = self::strip($s, self::ADJECTIVE);
        return $left === null ? null : (self::cut($left, self::PARTICIPLE) ?? $left);
    }
}
