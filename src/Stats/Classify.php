<?php
declare(strict_types=1);

namespace Ramonak\Stats;

/**
 * What a request says of its visitor, read from its headers alone: whether its browser is a robot by its own name, the
 * device, system and browser, and where the visit came from. Lists of names, not a library: the few families that make
 * up nearly all visits, kept here and extended when a report shows one missing.
 */
final class Classify
{
    /** The robots of search engines, whose 404s show what a search engine knows of a site and finds no more. */
    public const SEARCH_ROBOT = '~googlebot|yandexbot|yandexmobilebot|bingbot|applebot|duckduckbot|baiduspider|seznambot|qwantbot|petalbot|yeti/~i';

    /** Robots, tools and previews that name themselves so. */
    private const ROBOT = '~bot\b|bot/|crawl|spider|slurp|scrape|fetch|preview|monitor|uptime|check|scan|lighthouse|pagespeed|headless|phantom|'
        . 'curl|wget|python|httpx|aiohttp|go-http|okhttp|java/|libwww|perl|ruby|node-fetch|axios|guzzle|postman|insomnia|facebookexternalhit|'
        . 'embedly|whatsapp|telegrambot|skypeuripreview|vkshare|yandex(?:images|metrika|favicons|webmaster|direct|accessibility|turbo|renderresources)|mail\.ru_bot|bingpreview|google-|apis-google|'
        . 'feedfetcher|mediapartners|adsbot|ahrefs|semrush|mj12|dotbot|petalbot|bytespider|gptbot|chatgpt-user|claude|anthropic|perplexity|ccbot|'
        . 'amazonbot|applebot|duckduckbot|baiduspider|sogou|exabot|seznambot|qwantify|archive\.org|ia_archiver|validator|^$~i';

    /**
     * The robots of AI services by the name they give: [name, why it reads]: train (pages for a model), search (an index
     * its answers cite) or asked (a person asked the assistant, which opened the page at once). A name can be borrowed.
     */
    private const AI = [
        '~OAI-SearchBot~i' => ['OAI-SearchBot', 'search'], '~ChatGPT-User~i' => ['ChatGPT-User', 'asked'], '~GPTBot~i' => ['GPTBot', 'train'],
        '~Claude-SearchBot~i' => ['Claude-SearchBot', 'search'], '~Claude-User~i' => ['Claude-User', 'asked'], '~ClaudeBot|anthropic-ai|Claude-Web~i' => ['ClaudeBot', 'train'],
        '~Perplexity-User~i' => ['Perplexity-User', 'asked'], '~PerplexityBot~i' => ['PerplexityBot', 'search'],
        '~MistralAI-User~i' => ['MistralAI-User', 'asked'], '~DuckAssistBot~i' => ['DuckAssistBot', 'search'],
        '~Google-CloudVertexBot~i' => ['Google-CloudVertexBot', 'search'], '~GoogleOther~i' => ['GoogleOther', 'train'],
        '~meta-externalagent~i' => ['Meta-ExternalAgent', 'train'], '~meta-externalfetcher~i' => ['Meta-ExternalFetcher', 'asked'],
        '~Amazonbot~i' => ['Amazonbot', 'train'], '~Bytespider~i' => ['Bytespider', 'train'], '~CCBot~i' => ['CCBot', 'train'],
        '~cohere-ai|cohere-training~i' => ['Cohere', 'train'], '~DeepSeekBot~i' => ['DeepSeekBot', 'train'],
    ];

    /** host pattern => [kind, name]: the first that matches, so a more particular host comes before a general one */
    private const SOURCES = [
        '~(^|\.)gemini\.google\.~' => ['ai', 'Gemini'],
        '~(^|\.)(chatgpt\.com|chat\.openai\.com)$~' => ['ai', 'ChatGPT'],
        '~(^|\.)perplexity\.ai$~' => ['ai', 'Perplexity'],
        '~(^|\.)claude\.ai$~' => ['ai', 'Claude'],
        '~(^|\.)copilot\.microsoft\.com$~' => ['ai', 'Copilot'],
        '~(^|\.)(chat\.)?deepseek\.com$~' => ['ai', 'DeepSeek'],
        '~(^|\.)grok\.com$~' => ['ai', 'Grok'],
        '~(^|\.)alice\.yandex\.~' => ['ai', 'Alice'],
        '~(^|\.)(google\.[a-z.]+|googlequicksearchbox)$~' => ['search', 'Google'],
        '~(^|\.)(yandex\.[a-z.]+|ya\.ru|ru\.yandex\.searchplugin|yandex\.searchapp)$~' => ['search', 'Yandex'],
        '~(^|\.)bing\.com$~' => ['search', 'Bing'],
        '~(^|\.)duckduckgo\.com$~' => ['search', 'DuckDuckGo'],
        '~(^|\.)yahoo\.[a-z.]+$~' => ['search', 'Yahoo'],
        '~(^|\.)ecosia\.org$~' => ['search', 'Ecosia'],
        '~(^|\.)search\.brave\.com$~' => ['search', 'Brave'],
        '~(^|\.)startpage\.com$~' => ['search', 'Startpage'],
        '~(^|\.)qwant\.com$~' => ['search', 'Qwant'],
        '~(^|\.)baidu\.com$~' => ['search', 'Baidu'],
        '~(^|\.)(go\.)?mail\.ru$~' => ['search', 'Mail.ru'],
        '~(^|\.)rambler\.ru$~' => ['search', 'Rambler'],
        '~(^|\.)seznam\.cz$~' => ['search', 'Seznam'],
        '~(^|\.)naver\.com$~' => ['search', 'Naver'],
        '~(^|\.)(facebook\.com|fb\.com|fb\.me|com\.facebook\.katana)$~' => ['social', 'Facebook'],
        '~(^|\.)(instagram\.com|com\.instagram\.android)$~' => ['social', 'Instagram'],
        '~(^|\.)(t\.me|telegram\.org|web\.telegram\.org|org\.telegram\.messenger)$~' => ['social', 'Telegram'],
        '~(^|\.)(vk\.com|vk\.ru|m\.vk\.com)$~' => ['social', 'VK'],
        '~(^|\.)ok\.ru$~' => ['social', 'Odnoklassniki'],
        '~(^|\.)(linkedin\.com|lnkd\.in|com\.linkedin\.android)$~' => ['social', 'LinkedIn'],
        '~(^|\.)(x\.com|twitter\.com|t\.co)$~' => ['social', 'X'],
        '~(^|\.)(youtube\.com|youtu\.be)$~' => ['social', 'YouTube'],
        '~(^|\.)reddit\.com$~' => ['social', 'Reddit'],
        '~(^|\.)(whatsapp\.com|wa\.me)$~' => ['social', 'WhatsApp'],
        '~(^|\.)threads\.(net|com)$~' => ['social', 'Threads'],
        '~(^|\.)pinterest\.[a-z.]+$~' => ['social', 'Pinterest'],
    ];

    public static function robot(string $agent): bool
    {
        return preg_match(self::ROBOT, $agent) === 1 || self::ai($agent) !== null;
    }

    /** The name of the AI service's robot an agent is, or null. */
    public static function ai(string $agent): ?string
    {
        foreach (self::AI as $pattern => [$name]) {
            if (preg_match($pattern, $agent)) {
                return $name;
            }
        }
        return null;
    }

    /** Why a robot of ai() reads pages: train, search or asked; '' for a name no longer listed. */
    public static function aiPurpose(string $robot): string
    {
        return array_column(self::AI, 1, 0)[$robot] ?? '';
    }

    /** @return array{device:string,os:string,browser:string} */
    public static function agent(string $agent): array
    {
        $os = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            (bool) preg_match('~iPhone|iPad|iPod|CPU (iPhone )?OS~', $agent) => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Macintosh') || str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') || str_contains($agent, 'X11') => 'Linux',
            default => '',
        };
        $device = match (true) {
            (bool) preg_match('~iPad|Tablet|Tab(?!le)|Kindle|Silk~', $agent) || ($os === 'Android' && !str_contains($agent, 'Mobile')) => 'tablet',
            (bool) preg_match('~Mobile|iPhone|iPod|Android~', $agent) => 'smartphone',
            $os !== '' => 'desktop',
            default => '',
        };
        $browser = match (true) {
            (bool) preg_match('~YaBrowser|YaSearchBrowser|YandexSearch~', $agent) => 'Yandex Browser',
            (bool) preg_match('~Edg(e|A|iOS)?/~', $agent) => 'Edge',
            (bool) preg_match('~OPR/|Opera|OPT/~', $agent) => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            (bool) preg_match('~Firefox/|FxiOS/~', $agent) => 'Firefox',
            (bool) preg_match('~Chrome/|CriOS/|Chromium/~', $agent) => 'Chrome',
            (bool) preg_match('~Version/[\d.]+.*Safari/~', $agent) => 'Safari',
            default => '',
        };
        return ['device' => $device, 'os' => $os, 'browser' => $browser];
    }

    /**
     * Where a visit came from, by the query of its first page and its referrer: a campaign by its tags (utm_*, or the
     * click marks of Google Ads and Yandex Direct), else a search engine, social network, assistant or another site by the
     * referrer's host, else direct. The stable report dimension stays coarse; Collect keeps the original separately.
     * @return array{source:string,source_name:string,referrer:string,campaign:string}
     */
    public static function source(string $query, string $referrer, array $ownHosts): array
    {
        parse_str($query, $q);
        $tag = fn (string $k): string => is_string($q[$k] ?? null) ? mb_substr(trim($q[$k]), 0, 100) : '';
        $r = parse_url($referrer) ?: [];
        $host = strtolower((string) ($r['host'] ?? ''));
        $host = (string) preg_replace('/^www\./', '', $host);
        $own = $host !== '' && in_array($host, array_map(fn ($h) => (string) preg_replace('/^www\./', '', $h), $ownHosts), true);
        $kept = $host === '' || $own ? '' : $host . (isset($r['path']) && $r['path'] !== '/' ? mb_substr((string) $r['path'], 0, 150) : '');
        if ($tag('utm_source') !== '' || $tag('utm_campaign') !== '') {
            // the tags an ad carries, as Yandex Direct and Google Ads fill them in: campaign, channel, keyword, ad
            return ['source' => 'campaign', 'source_name' => $tag('utm_source') ?: $host, 'referrer' => $kept, 'campaign' => $tag('utm_campaign'),
                'medium' => $tag('utm_medium'), 'term' => $tag('utm_term'), 'content' => $tag('utm_content')];
        }
        foreach (['gclid' => 'Google Ads', 'yclid' => 'Yandex Direct', 'msclkid' => 'Microsoft Ads'] as $mark => $name) {
            if ($tag($mark) !== '') {
                return ['source' => 'campaign', 'source_name' => $name, 'referrer' => $kept, 'campaign' => ''];
            }
        }
        if ($host === '' || $own) {
            return ['source' => 'direct', 'source_name' => '', 'referrer' => '', 'campaign' => ''];
        }
        foreach (self::SOURCES as $pattern => [$kind, $name]) {
            if (preg_match($pattern, $host)) {
                return ['source' => $kind, 'source_name' => $name, 'referrer' => $kind === 'search' ? $host : $kept, 'campaign' => ''];
            }
        }
        return ['source' => 'website', 'source_name' => $host, 'referrer' => $kept, 'campaign' => ''];
    }

    /** A search phrase actually present in a recognized organic referrer, never inferred from the landing page. */
    public static function searchPhrase(string $referrer, array $source): ?string
    {
        if (($source['source'] ?? '') !== 'search') {
            return null;
        }
        parse_str((string) (parse_url($referrer, PHP_URL_QUERY) ?? ''), $params);
        $keys = match ($source['source_name'] ?? '') {
            'Yandex', 'Rambler' => ['text', 'query'],
            'Yahoo' => ['p'],
            'Baidu' => ['wd', 'word'],
            'Naver' => ['query'],
            default => ['q', 'query'],
        };
        foreach ($keys as $key) {
            if (is_string($params[$key] ?? null) && trim($params[$key]) !== '') {
                return $params[$key];
            }
        }
        return null;
    }

    /** A search of the site as kept: no addresses of mail and no long numbers, which may be a person's. */
    public static function mask(string $term): string
    {
        $term = (string) preg_replace('/\S+@\S+/', '[email]', trim($term));
        $term = (string) preg_replace_callback('/\d[\d\s()+-]{4,}\d/', fn ($m) => strlen((string) preg_replace('/\D/', '', $m[0])) < 6 ? $m[0] : '[number]', $term);
        return mb_substr($term, 0, 100);
    }
}
