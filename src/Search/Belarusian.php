<?php
declare(strict_types=1);

namespace Ramonak\Search;

/**
 * Belarusian words to their stems, which Snowball has no algorithm for: the longest ending of a noun, an adjective, a
 * participle or a verb is cut, as long as three letters stay. Light, like the light stemmers of other Slavic languages:
 * the forms of one word meet, and a word never loses its root.
 */
final class Belarusian
{
    private const MIN = 3;
    /** @var list<string>|null */
    private static ?array $endings = null;

    public static function stem(string $word): string
    {
        $word = mb_strtolower($word);
        // a reflexive verb first: вучыцца, вучыўся
        foreach (['цца', 'ся', 'ца'] as $r) {
            if (mb_strlen($word) - mb_strlen($r) >= self::MIN + 2 && str_ends_with($word, $r)) {
                $word = mb_substr($word, 0, -mb_strlen($r));
                break;
            }
        }
        foreach (self::endings() as $e) {
            if (str_ends_with($word, $e) && mb_strlen($word) - mb_strlen($e) >= self::MIN) {
                return mb_substr($word, 0, -mb_strlen($e));
            }
        }
        return $word;
    }

    /** @return list<string> longest first */
    private static function endings(): array
    {
        if (self::$endings !== null) {
            return self::$endings;
        }
        $all = [
            // adjectives and participles
            'ымі', 'імі', 'ога', 'ага', 'яга', 'аму', 'яму', 'ому', 'ая', 'яя', 'ае', 'яе', 'ую', 'юю', 'ыя', 'ія', 'ых', 'іх', 'ым', 'ім', 'ой', 'ай', 'ей', 'ою', 'ыі',
            'ны', 'ні', 'ная', 'нае', 'ных', 'ным', 'ла', 'лі', 'ло', 'ўшы', 'ўся',
            // nouns
            'амі', 'ямі', 'ах', 'ях', 'ам', 'ям', 'ом', 'ём', 'ём', 'аў', 'яў', 'оў', 'ёў', 'еў', 'ую', 'ей', 'ію', 'ія', 'іі', 'ыі',
            'а', 'я', 'о', 'е', 'у', 'ю', 'ы', 'і', 'ь',
            // verbs
            'уць', 'юць', 'аць', 'яць', 'ець', 'іць', 'ыць', 'аюць', 'яюць', 'ееш', 'еце', 'ішы', 'іце', 'ыце', 'ем', 'ім', 'ыш', 'іш', 'еш', 'ець', 'ць', 'ў', 'ла',
        ];
        $all = array_values(array_unique($all));
        usort($all, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return self::$endings = $all;
    }
}
