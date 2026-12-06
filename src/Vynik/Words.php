<?php
declare(strict_types=1);

namespace Ramonak\Vynik;

/** The words of vynik in the languages it speaks, Russian and English, the reader's by their browser. */
final class Words
{
    private const WORDS = [
        'ru' => [
            'title' => 'Статистика', 'overview' => 'Обзор', 'journal' => 'Журнал посещений', 'enter' => 'Войти через Ключницу', 'leave' => 'Выйти',
            'enter_why' => 'Статистика сайта открыта только тем, кому владелец дал доступ в Ключнице.', 'no_klucnik' => 'Вход для этого сайта ещё не настроен.',
            'pass_refused' => 'Пропуск не подошёл: он устарел, уже использован или выдан для другого сайта. Войдите ещё раз.',
            'visits' => 'Визиты', 'pages' => 'Просмотры', 'leads' => 'Заявки', 'bounce_rate' => 'Отказы', 'average' => 'Среднее время',
            'by_day' => 'По дням', 'last_24' => 'Последние 24 часа', 'period' => 'Период', 'days_7' => '7 дней', 'days_30' => '30 дней',
            'days_90' => '90 дней', 'days_365' => 'Год', 'from' => 'с', 'to' => 'по', 'show' => 'Показать', 'more' => 'Все', 'earlier' => 'Раньше',
            'nothing' => 'За этот период ничего нет.', 'unknown' => 'не определено', 'requests' => 'Страницы визита', 'lead' => 'заявка',
            'search_kind' => 'поиск по сайту', 'value' => 'Значение', 'of_visits' => 'доля визитов',
            'phrases' => 'Поисковые фразы', 'by_phrase' => 'По фразам', 'by_page' => 'По страницам', 'phrase' => 'Фраза', 'page' => 'Страница', 'engines' => 'Поисковики',
            'impressions' => 'Показы', 'clicks' => 'Переходы', 'ctr' => 'CTR', 'position' => 'Позиция', 'latest' => 'данные по',
            'phrases_note' => 'Фразы, показы и позиции сообщают сами поисковики (Google Search Console и Яндекс Вебмастер) с задержкой в 2–3 дня.',
            'no_phrases' => 'Поисковики ещё не прислали фраз за этот период.',
            'd_medium' => 'Каналы рекламы', 'd_term' => 'Ключевые слова рекламы', 'd_content' => 'Объявления',
            'd_page' => 'Страницы', 'd_entry' => 'Страницы входа', 'd_exit' => 'Страницы выхода', 'd_source_name' => 'Источники', 'd_source' => 'Типы источников',
            'd_referrer' => 'Ссылающиеся сайты', 'd_campaign' => 'Кампании', 'd_search' => 'Поиск по сайту', 'd_lead' => 'Заявки по страницам',
            'd_country' => 'Страны', 'd_device' => 'Устройства', 'd_os' => 'Системы', 'd_browser' => 'Браузеры', 'd_lang' => 'Языки',
            's_direct' => 'Прямые заходы', 's_search' => 'Поиск', 's_social' => 'Соцсети', 's_ai' => 'ИИ-помощники', 's_website' => 'Сайты', 's_campaign' => 'Реклама и рассылки',
            'v_desktop' => 'Компьютер', 'v_smartphone' => 'Смартфон', 'v_tablet' => 'Планшет',
        ],
        'en' => [
            'title' => 'Statistics', 'overview' => 'Overview', 'journal' => 'Visits log', 'enter' => 'Sign in with Klučnik', 'leave' => 'Sign out',
            'enter_why' => "The site's statistics are open only to those its owner gave access in Klučnik.", 'no_klucnik' => 'Signing in is not set up for this site yet.',
            'pass_refused' => 'The pass did not fit: it is out of date, already used or given for another site. Please sign in again.',
            'visits' => 'Visits', 'pages' => 'Pageviews', 'leads' => 'Leads', 'bounce_rate' => 'Bounces', 'average' => 'Average time',
            'by_day' => 'By day', 'last_24' => 'Last 24 hours', 'period' => 'Period', 'days_7' => '7 days', 'days_30' => '30 days',
            'days_90' => '90 days', 'days_365' => 'Year', 'from' => 'from', 'to' => 'to', 'show' => 'Show', 'more' => 'All', 'earlier' => 'Earlier',
            'nothing' => 'Nothing in this period.', 'unknown' => 'unknown', 'requests' => 'Pages of the visit', 'lead' => 'lead',
            'search_kind' => 'site search', 'value' => 'Value', 'of_visits' => 'share of visits',
            'phrases' => 'Search phrases', 'by_phrase' => 'By phrase', 'by_page' => 'By page', 'phrase' => 'Phrase', 'page' => 'Page', 'engines' => 'Engines',
            'impressions' => 'Impressions', 'clicks' => 'Clicks', 'ctr' => 'CTR', 'position' => 'Position', 'latest' => 'reported until',
            'phrases_note' => 'Phrases, impressions and positions are reported by the search engines themselves (Google Search Console and Yandex Webmaster), two or three days late.',
            'no_phrases' => 'The search engines have reported no phrases for this period yet.',
            'd_medium' => 'Ad channels', 'd_term' => 'Ad keywords', 'd_content' => 'Ads',
            'd_page' => 'Pages', 'd_entry' => 'Entry pages', 'd_exit' => 'Exit pages', 'd_source_name' => 'Sources', 'd_source' => 'Kinds of source',
            'd_referrer' => 'Referring sites', 'd_campaign' => 'Campaigns', 'd_search' => 'Site search', 'd_lead' => 'Leads by page',
            'd_country' => 'Countries', 'd_device' => 'Devices', 'd_os' => 'Systems', 'd_browser' => 'Browsers', 'd_lang' => 'Languages',
            's_direct' => 'Direct', 's_search' => 'Search', 's_social' => 'Social networks', 's_ai' => 'AI assistants', 's_website' => 'Websites', 's_campaign' => 'Ads and mailings',
            'v_desktop' => 'Desktop', 'v_smartphone' => 'Smartphone', 'v_tablet' => 'Tablet',
        ],
    ];

    public function __construct(public readonly string $lang) {}

    /** Russian for a browser that prefers Russian, Belarusian or Ukrainian before English, else English. */
    public static function forBrowser(?string $acceptLanguage): self
    {
        foreach (explode(',', strtolower((string) $acceptLanguage)) as $part) {
            $tag = substr(trim(explode(';', $part)[0]), 0, 2);
            if (in_array($tag, ['ru', 'be', 'uk'], true)) {
                return new self('ru');
            }
            if ($tag === 'en') {
                return new self('en');
            }
        }
        return new self('ru');
    }

    public function __invoke(string $key): string
    {
        return self::WORDS[$this->lang][$key] ?? self::WORDS['en'][$key] ?? $key;
    }

    /** @return array<string,string> */
    public function all(): array
    {
        return self::WORDS[$this->lang];
    }

    /** A value of a dimension as a reader sees it. */
    public function value(string $dimension, string $value): string
    {
        if ($value === '') {
            return $this('unknown');
        }
        switch ($dimension) {
            case 'source':
                return $this('s_' . $value);
            case 'source_name':
                [$kind, $name] = array_pad(explode('|', $value, 2), 2, '');
                return $name === '' ? $this('s_' . $kind) : $name . ' · ' . mb_strtolower($this('s_' . $kind));
            case 'device':
                return $this('v_' . $value);
            case 'country':
                $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $value, $this->lang) : '';
                return self::flag($value) . ' ' . ($name !== '' && $name !== $value ? $name : $value);
            case 'lang':
                $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayLanguage($value, $this->lang) : '';
                return $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1) : $value;
            default:
                return $value;
        }
    }

    public static function flag(string $country): string
    {
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            return '';
        }
        return mb_chr(0x1F1E6 + ord($country[0]) - 65) . mb_chr(0x1F1E6 + ord($country[1]) - 65);
    }
}
