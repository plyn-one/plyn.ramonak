<?php
declare(strict_types=1);

namespace Ramonak\Search;

/**
 * The text of a page as search reads it: the words of its fields, and each word reduced to its stem, so that a word is
 * found in any of its forms. Russian by Snowball (Russian.php), English by the first step of Porter2 (English.php),
 * Belarusian, which Snowball has not, by its endings (Belarusian.php); a
 * word of another script by its own language's rules (Latin by English, Cyrillic by Russian unless the page is Belarusian);
 * anything else as it is.
 */
final class Text
{
    /** the field types whose words are searched; a field that is not translated (a code, an address, a date) is not */
    private const TYPES = ['text', 'html', 'textarea', 'markdown'];
    public const BODY_LIMIT = 100000;

    /** @var array<string,string> */
    private static array $memo = [];

    /**
     * The searchable text of a version's fields, as the kind declares them: its title, and the rest as one plain text.
     * @param array<string,mixed> $fields
     * @param array<string,array<string,mixed>> $declared the kind's fields (site.json kinds.<kind>.fields)
     * @return array{title:string, body:string}
     */
    public static function ofFields(array $fields, array $declared): array
    {
        $title = self::plain((string) ($fields['title'] ?? $fields['seo_title'] ?? ''));
        $parts = [];
        foreach ($fields as $name => $value) {
            $type = (string) ($declared[$name]['type'] ?? (is_string($value) ? 'text' : ''));
            if ($name === 'title' || !in_array($type, self::TYPES, true) || ($declared[$name]['translate'] ?? true) === false) {
                continue;
            }
            foreach (self::strings($value) as $s) {
                $s = $type === 'html' ? self::plain($s) : self::squeeze($s);
                if ($s !== '' && !preg_match('~^(https?:)?//\S+$~', $s) && !self::echoesTitle($s, $title)) {
                    $parts[] = $s;
                }
            }
        }
        return ['title' => $title, 'body' => mb_substr(implode("\n", array_unique($parts)), 0, self::BODY_LIMIT)];
    }

    /**
     * Whether a short field only says the title again (a crumb, a menu label, an SEO title with the site's name): such
     * fields would open every passage with the title once more.
     */
    private static function echoesTitle(string $s, string $title): bool
    {
        if ($title === '' || mb_strlen($s) > 160) {
            return false;
        }
        $s = mb_strtolower($s);
        $title = mb_strtolower($title);
        return str_contains($title, $s) || (str_starts_with($s, $title) && str_contains($s, ' | '));
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $v) {
            array_push($out, ...self::strings($v));
        }
        return $out;
    }

    /** HTML as the text a reader sees: no tags, comments, scripts or styles; a block ends a line. */
    public static function plain(string $html): string
    {
        $html = (string) preg_replace(['~<!--.*?-->~s', '~<(script|style|template)\b.*?</\1>~is'], ' ', $html);
        $html = (string) preg_replace('~<(br|/p|/h[1-6]|/li|/tr|/div|/section|/figcaption|/blockquote)\b[^>]*>~i', "\n", $html);
        return self::squeeze(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function squeeze(string $s): string
    {
        return trim((string) preg_replace(['~[ \t\x{00A0}]+~u', '~\s*\n\s*~u'], [' ', "\n"], $s));
    }

    /** @return list<string> the words of a text, in lower case, ё as е */
    public static function words(string $text): array
    {
        preg_match_all('~[\p{L}\p{N}]+(?:[\'\x{2019}][\p{L}]+)?~u', mb_strtolower($text), $m);
        return array_map(fn ($w) => str_replace(['ё', "'", "\xE2\x80\x99"], ['е', '', ''], $w), $m[0]);
    }

    /** @return list<string> the stems of a text's words, in order */
    public static function terms(string $text, string $lang): array
    {
        return array_map(fn ($w) => self::stem($w, $lang), self::words($text));
    }

    public static function stem(string $word, string $lang): string
    {
        $key = $lang . ':' . $word;
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        if (count(self::$memo) > 50000) {
            self::$memo = [];
        }
        $stem = match (true) {
            preg_match('~\p{N}~u', $word) === 1 || mb_strlen($word) < 3 => $word,
            preg_match('~^[a-z]+$~', $word) === 1 => English::stem($word),
            preg_match('~^[\p{Cyrillic}]+$~u', $word) !== 1 => $word,
            $lang === 'be' || preg_match('~[ўі]~u', $word) === 1 => Belarusian::stem($word),
            default => Russian::stem($word),
        };
        return self::$memo[$key] = $stem;
    }

    /** The stems of a text as one string for a full-text index, in order: how often a stem occurs weighs in its rank. */
    public static function indexed(string $text, string $lang): string
    {
        return implode(' ', self::terms($text, $lang));
    }
}
