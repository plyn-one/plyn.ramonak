<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * One site as a request sees it: its row, its domains and languages, and its declaration (site.json in its own
 * directory): kinds of content with their fields and templates. Read once per process and kept compiled.
 */
final class Site
{
    /**
     * @param array<string,array{prefix:string,machine:bool,position:int}> $languages
     * @param array<string,string> $domains domain => role
     * @param array<string,mixed> $declaration
     */
    public function __construct(
        public readonly int $id,
        public readonly string $key,
        public readonly string $defaultLanguage,
        public readonly bool $indexable,
        public readonly array $languages,
        public readonly array $domains,
        public readonly array $declaration,
        public readonly string $dir,
    ) {}

    public function primaryDomain(): string
    {
        return (string) (array_search('primary', $this->domains, true) ?: array_key_first($this->domains));
    }

    /** @return array<string,mixed> */
    public function kind(string $kind): array
    {
        $k = $this->declaration['kinds'][$kind] ?? null;
        if (!is_array($k)) {
            throw new OperationError('kind_unknown', "The site {$this->key} declares no kind {$kind}");
        }
        return $k;
    }

    /** A fragment is versioned content included by templates, with no public page of its own. */
    public function isFragment(string $kind): bool
    {
        return ($this->declaration['kinds'][$kind]['fragment'] ?? false) === true;
    }

    /** The language a path is in, and the path without its prefix. */
    public function language(string $path): string
    {
        $first = explode('/', trim($path, '/'))[0] ?? '';
        foreach ($this->languages as $lang => $l) {
            if ($l['prefix'] !== '' && $l['prefix'] === $first) {
                return $lang;
            }
        }
        foreach ($this->languages as $lang => $l) {
            if ($l['prefix'] === '') {
                return $lang;
            }
        }
        return $this->defaultLanguage;
    }

    /** Whether every language has its prefix, so that the root chooses a language for the visitor. */
    public function prefixedOnly(): bool
    {
        foreach ($this->languages as $l) {
            if ($l['prefix'] === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * The language the root sends a visitor to: the first of their browser's languages the site has, by Accept-Language
     * and its q-values; otherwise the site's default language, which is also x-default for search engines. A tag asked
     * for is looked up whole, then without its last part, again and again (RFC 4647, lookup): be-Latn-BY finds be-Latn
     * where the site has it, else be. Only the languages of $homes (Routes::homes) are chosen from, the default one too;
     * where there are none, the default.
     * @param list<string> $homes
     */
    public function negotiate(?string $acceptLanguage, array $homes): string
    {
        $wanted = [];
        foreach (explode(',', (string) $acceptLanguage) as $i => $part) {
            if (preg_match('/^\s*([A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*)\s*(?:;\s*q\s*=\s*([0-9.]+))?\s*$/', $part, $m)) {
                $wanted[] = [strtolower($m[1]), isset($m[2]) ? (float) $m[2] : 1.0, $i];
            }
        }
        usort($wanted, fn ($a, $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]);
        $tags = [];
        foreach ($homes as $lang) {
            $tags[strtolower($lang)] = $lang;
        }
        foreach ($wanted as [$tag, $q]) {
            for (; $q > 0 && $tag !== ''; $tag = substr($tag, 0, (int) strrpos($tag, '-'))) {
                if (isset($tags[$tag])) {
                    return $tags[$tag];
                }
            }
        }
        return in_array($this->defaultLanguage, $homes, true) ? $this->defaultLanguage : ($homes[0] ?? $this->defaultLanguage);
    }

    /** The locale the pages of a language name in og:locale, as en_GB: site.json languages[].locale, else the tag itself. */
    public function locale(string $lang): string
    {
        foreach ($this->declaration['languages'] ?? [] as $l) {
            if (($l['lang'] ?? null) === $lang && is_string($l['locale'] ?? null)) {
                return $l['locale'];
            }
        }
        return $lang;
    }

    public function home(string $lang): string
    {
        $prefix = $this->languages[$lang]['prefix'] ?? '';
        return $prefix === '' ? '/' : '/' . $prefix;
    }

    public function url(string $path): string
    {
        return 'https://' . $this->primaryDomain() . $path;
    }

    public function name(string $lang): string
    {
        $name = $this->declaration['name'] ?? $this->key;
        return is_array($name) ? (string) ($name[$lang] ?? $name[$this->defaultLanguage] ?? reset($name)) : (string) $name;
    }
}
