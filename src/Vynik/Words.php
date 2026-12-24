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
            'search_kind' => 'поиск по сайту', 'value' => 'Значение', 'nothing_found' => 'ничего не найдено', 'click_kind' => 'нажатие', 'lead_rate' => 'С заявкой', 'of_visits' => 'доля визитов',
            'phrases' => 'Поисковые фразы', 'by_phrase' => 'По фразам', 'by_page' => 'По страницам', 'phrase' => 'Фраза', 'page' => 'Страница', 'engines' => 'Поисковики',
            'impressions' => 'Показы', 'clicks' => 'Переходы', 'ctr' => 'CTR', 'position' => 'Позиция', 'latest' => 'данные по',
            'phrases_note' => 'Фразы, показы и позиции сообщают сами поисковики (Google Search Console и Яндекс Вебмастер) с задержкой в 2–3 дня.',
            'no_phrases' => 'Поисковики ещё не прислали фраз за этот период.',
            'd_medium' => 'Каналы рекламы', 'd_term' => 'Ключевые слова рекламы', 'd_content' => 'Объявления',
            'd_page' => 'Страницы', 'd_entry' => 'Страницы входа', 'd_exit' => 'Страницы выхода', 'd_source_name' => 'Источники', 'd_source' => 'Типы источников',
            'd_referrer' => 'Ссылающиеся сайты', 'd_campaign' => 'Кампании', 'd_search' => 'Поиск по сайту', 'd_search_empty' => 'Поиск без результатов', 'd_lead' => 'Заявки по страницам',
            'd_country' => 'Страны', 'd_device' => 'Устройства', 'd_os' => 'Системы', 'd_browser' => 'Браузеры', 'd_lang' => 'Языки',
            'clicked' => 'Нажатия', 'clicked_what' => 'На что нажимали', 'clicked_where' => 'На каких страницах', 'times' => 'Раз',
            'clicked_note' => 'Здесь то, что сайт просит считать: контакты, формы и всё, что отмечено в его шаблонах. Сайт узнаёт только название и страницу, а не то, что писали в форму.',
            'c_phone' => 'Телефон', 'c_email' => 'Почта', 'c_sms' => 'SMS', 'c_viber' => 'Viber', 'c_telegram' => 'Telegram', 'c_whatsapp' => 'WhatsApp', 'c_signal' => 'Signal', 'c_messenger' => 'Messenger',
            'c_form-start' => 'Начали заполнять форму', 'c_form-send' => 'Нажали «отправить» в форме',
            'robots' => 'ИИ-роботы', 'robots_which' => 'Кто читает', 'robots_pages' => 'Что читают', 'robot' => 'Робот', 'purpose' => 'Зачем', 'reads' => 'Прочтений', 'pages_n' => 'Страниц', 'last_day' => 'Последний раз',
            'robots_note' => 'Роботы названы так, как представились сами; имя можно и подделать. В визиты они не входят.',
            'p_train' => 'для обучения модели', 'p_search' => 'для поиска с ИИ', 'p_asked' => 'по просьбе человека',
            'health' => 'Скорость и ошибки', 'slowest' => 'Самые долгие страницы', 'errors' => 'Ошибки сервера', 'answers' => 'Ответов', 'average_time' => 'В среднем', 'longest' => 'Дольше всего', 'slow_n' => 'Дольше секунды',
            'error_code' => 'Код', 'no_errors' => 'Ошибок сервера не было.', 'no_times' => 'Журнал этого хостинга не сообщает времени ответа.',
            'health_note' => 'Считаются все ответы, людям и роботам. Время включает передачу страницы посетителю, поэтому медленная связь тоже его увеличивает.',
            's_direct' => 'Прямые заходы', 's_search' => 'Поиск', 's_social' => 'Соцсети', 's_ai' => 'ИИ-помощники', 's_website' => 'Сайты', 's_campaign' => 'Реклама и рассылки',
            'v_desktop' => 'Компьютер', 'v_smartphone' => 'Смартфон', 'v_tablet' => 'Планшет',
        ],
        'en' => [
            'title' => 'Statistics', 'overview' => 'Overview', 'journal' => 'Visits log', 'enter' => 'Sign in with Klucnik', 'leave' => 'Sign out',
            'enter_why' => "The site's statistics are open only to those its owner gave access in Klucnik.", 'no_klucnik' => 'Signing in is not set up for this site yet.',
            'pass_refused' => 'The pass did not fit: it is out of date, already used or given for another site. Please sign in again.',
            'visits' => 'Visits', 'pages' => 'Pageviews', 'leads' => 'Leads', 'bounce_rate' => 'Bounces', 'average' => 'Average time',
            'by_day' => 'By day', 'last_24' => 'Last 24 hours', 'period' => 'Period', 'days_7' => '7 days', 'days_30' => '30 days',
            'days_90' => '90 days', 'days_365' => 'Year', 'from' => 'from', 'to' => 'to', 'show' => 'Show', 'more' => 'All', 'earlier' => 'Earlier',
            'nothing' => 'Nothing in this period.', 'unknown' => 'unknown', 'requests' => 'Pages of the visit', 'lead' => 'lead',
            'search_kind' => 'site search', 'value' => 'Value', 'nothing_found' => 'nothing found', 'click_kind' => 'click', 'lead_rate' => 'With a lead', 'of_visits' => 'share of visits',
            'phrases' => 'Search phrases', 'by_phrase' => 'By phrase', 'by_page' => 'By page', 'phrase' => 'Phrase', 'page' => 'Page', 'engines' => 'Engines',
            'impressions' => 'Impressions', 'clicks' => 'Clicks', 'ctr' => 'CTR', 'position' => 'Position', 'latest' => 'reported until',
            'phrases_note' => 'Phrases, impressions and positions are reported by the search engines themselves (Google Search Console and Yandex Webmaster), two or three days late.',
            'no_phrases' => 'The search engines have reported no phrases for this period yet.',
            'd_medium' => 'Ad channels', 'd_term' => 'Ad keywords', 'd_content' => 'Ads',
            'd_page' => 'Pages', 'd_entry' => 'Entry pages', 'd_exit' => 'Exit pages', 'd_source_name' => 'Sources', 'd_source' => 'Kinds of source',
            'd_referrer' => 'Referring sites', 'd_campaign' => 'Campaigns', 'd_search' => 'Site search', 'd_search_empty' => 'Searches that found nothing', 'd_lead' => 'Leads by page',
            'd_country' => 'Countries', 'd_device' => 'Devices', 'd_os' => 'Systems', 'd_browser' => 'Browsers', 'd_lang' => 'Languages',
            'clicked' => 'Clicks', 'clicked_what' => 'What was clicked', 'clicked_where' => 'On which pages', 'times' => 'Times',
            'clicked_note' => 'What the site asks to count: contacts, forms and whatever its templates mark. The site is told only the name and the page, not what was written in a form.',
            'c_phone' => 'Phone', 'c_email' => 'Email', 'c_sms' => 'SMS', 'c_viber' => 'Viber', 'c_telegram' => 'Telegram', 'c_whatsapp' => 'WhatsApp', 'c_signal' => 'Signal', 'c_messenger' => 'Messenger',
            'c_form-start' => 'Began to fill in the form', 'c_form-send' => 'Pressed send in the form',
            'robots' => 'AI robots', 'robots_which' => 'Who reads', 'robots_pages' => 'What they read', 'robot' => 'Robot', 'purpose' => 'Why', 'reads' => 'Reads', 'pages_n' => 'Pages', 'last_day' => 'Last time',
            'robots_note' => 'Robots are named as they name themselves, which can be forged. They are not among the visits.',
            'p_train' => 'to train a model', 'p_search' => 'for AI search', 'p_asked' => 'asked by a person',
            'health' => 'Speed and errors', 'slowest' => 'Slowest pages', 'errors' => 'Server errors', 'answers' => 'Answers', 'average_time' => 'On average', 'longest' => 'Longest', 'slow_n' => 'Over a second',
            'error_code' => 'Code', 'no_errors' => 'There were no server errors.', 'no_times' => 'The log of this hosting does not tell how long answers take.',
            'health_note' => 'All answers count, to people and robots. The time includes sending the page to the visitor, so a slow connection adds to it.',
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
            case 'click':
                // a name of clicks.js (phone, form-send:contact) in words; a name a template gives as it is
                [$name, $form] = array_pad(explode(':', $value, 2), 2, '');
                $word = $this('c_' . $name);
                return $word === 'c_' . $name ? $value : $word . ($form === '' ? '' : ': ' . $form);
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

    /** Milliseconds as a reader sees them: 85 ms, 1.2 s. */
    public function time(int $ms): string
    {
        [$s, $unit] = $this->lang === 'ru' ? [',', ['мс', 'с']] : ['.', ['ms', 's']];
        return $ms < 1000 ? $ms . "\u{202F}" . $unit[0] : number_format($ms / 1000, 1, $s, '') . "\u{202F}" . $unit[1];
    }

    public static function flag(string $country): string
    {
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            return '';
        }
        return mb_chr(0x1F1E6 + ord($country[0]) - 65) . mb_chr(0x1F1E6 + ord($country[1]) - 65);
    }
}
