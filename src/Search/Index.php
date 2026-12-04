<?php
declare(strict_types=1);

namespace Ramonak\Search;

use Ramonak\Db;
use Ramonak\Site;
use Ramonak\Sites;

/**
 * The search of the sites that declare it (site.json search): what a visitor can read, found by its words in any of
 * their forms. The index follows publications by itself: sync() takes what was published, moved, unpublished or deleted
 * since it last ran, so no operation has to remember it. MariaDB ranks with its full-text indexes, SQLite with FTS5; a
 * word of the title weighs more than one of the text. With a Meaning, the pages nearest in meaning join those found by
 * words, the two orders merged by their ranks (reciprocal rank fusion).
 */
final class Index
{
    /** the most results one query ranks; a page of them is cut from these */
    public const CANDIDATES = 1000;
    private const TITLE_WEIGHT = 3.0;

    /** @param Meaning|null $meaning the search by meaning, when the installation has a model for it */
    public function __construct(private Db $db, private Sites $sites, public readonly ?Meaning $meaning = null) {}

    /** @return array<string,mixed>|null a site's search declaration, or null when the site has none */
    public static function declared(Site $site): ?array
    {
        $s = $site->declaration['search'] ?? null;
        return is_array($s) ? $s : null;
    }

    /** The address of the results in a language: /<prefix>/<path>, or /<path> for a language with no prefix. */
    public static function path(Site $site, string $lang): ?string
    {
        $s = self::declared($site);
        if ($s === null) {
            return null;
        }
        $prefix = $site->languages[$lang]['prefix'] ?? '';
        $own = trim((string) ($s['path'] ?? 'search'), '/');
        return ($prefix === '' ? '' : '/' . $prefix) . '/' . $own;
    }

    /** The language whose results live at a path, or null when the path is no site's results. */
    public static function languageAt(Site $site, string $path): ?string
    {
        foreach (array_keys($site->languages) as $lang) {
            if (self::path($site, (string) $lang) === $path) {
                return (string) $lang;
            }
        }
        return null;
    }

    /**
     * Brings the index of every searching site up to its publications: up to $limit documents written or removed.
     * @return array{indexed:int, removed:int}
     */
    public function sync(int $limit = 500): array
    {
        $sites = [];
        foreach ($this->db->all('SELECT site_key FROM site') as $row) {
            try {
                $site = $this->sites->byKey((string) $row['site_key']);
            } catch (\Throwable) {
                // a site whose declaration cannot be read does not stop the search of the others (nor jobs:run)
                continue;
            }
            if ($site !== null && self::declared($site) !== null) {
                $sites[$site->id] = $site;
            }
        }
        $removed = 0;
        $indexed = 0;
        // what a visitor can no longer read: unpublished, moved out of its route, archived, deleted, or of a site that stopped searching
        $gone = $this->db->all("SELECT d.id FROM search_doc d
            LEFT JOIN publication p ON p.item_id = d.item_id AND p.lang = d.lang AND p.current = 1
            LEFT JOIN route r ON r.item_id = d.item_id AND r.lang = d.lang AND r.status = 200
            LEFT JOIN item i ON i.id = d.item_id
            WHERE p.id IS NULL OR r.item_id IS NULL OR i.id IS NULL OR i.state <> 'active' LIMIT " . max(1, $limit));
        foreach ($gone as $row) {
            $this->remove((int) $row['id']);
            $removed++;
        }
        foreach ($this->db->all('SELECT DISTINCT site_id FROM search_doc') as $row) {
            if (!isset($sites[(int) $row['site_id']])) {
                foreach ($this->db->all('SELECT id FROM search_doc WHERE site_id = ? LIMIT ' . max(1, $limit), [$row['site_id']]) as $doc) {
                    $this->remove((int) $doc['id']);
                    $removed++;
                }
            }
        }
        if ($sites === []) {
            return ['indexed' => 0, 'removed' => $removed];
        }
        // each searching site with the kinds it leaves out
        $scope = [];
        $params = [];
        foreach ($sites as $site) {
            $excluded = self::excluded($site);
            $scope[] = '(i.site_id = ?' . ($excluded === [] ? '' : ' AND i.kind NOT IN (' . implode(',', array_fill(0, count($excluded), '?')) . ')') . ')';
            array_push($params, $site->id, ...$excluded);
        }
        $due = $this->db->all("SELECT p.id AS publication_id, p.item_id, p.lang, r.path, i.site_id, i.kind, v.fields, d.id AS doc_id
            FROM publication p
            JOIN item i ON i.id = p.item_id AND i.state = 'active'
            JOIN route r ON r.item_id = p.item_id AND r.lang = p.lang AND r.status = 200
            JOIN item_version v ON v.id = p.version_id
            LEFT JOIN search_doc d ON d.item_id = p.item_id AND d.lang = p.lang
            WHERE p.current = 1 AND (" . implode(' OR ', $scope) . ') AND (d.id IS NULL OR d.publication_id <> p.id OR d.path <> r.path)
            ORDER BY p.id LIMIT ' . max(1, $limit), $params);
        foreach ($due as $row) {
            $this->write($sites[(int) $row['site_id']], $row);
            $indexed++;
        }
        // a kind excluded after it was indexed leaves the index too
        foreach ($sites as $site) {
            $excluded = self::excluded($site);
            if ($excluded !== []) {
                $marks = implode(',', array_fill(0, count($excluded), '?'));
                foreach ($this->db->all("SELECT id FROM search_doc WHERE site_id = ? AND kind IN ({$marks}) LIMIT " . max(1, $limit), [$site->id, ...$excluded]) as $doc) {
                    $this->remove((int) $doc['id']);
                    $removed++;
                }
            }
        }
        return ['indexed' => $indexed, 'removed' => $removed];
    }

    /** @return list<string> the kinds a site leaves out of its search (site.json search.exclude) */
    private static function excluded(Site $site): array
    {
        return array_values(array_filter((array) (self::declared($site)['exclude'] ?? []), 'is_string'));
    }

    private function write(Site $site, array $row): void
    {
        $fields = json_decode((string) $row['fields'], true) ?: [];
        $text = Text::ofFields($fields, (array) ($site->declaration['kinds'][$row['kind']]['fields'] ?? []));
        $lang = (string) $row['lang'];
        $values = [$row['publication_id'], $row['path'], $row['kind'], $text['title'], $text['body'],
            Text::indexed($text['title'], $lang), Text::indexed($text['title'] . "\n" . $text['body'], $lang), $this->db->now()];
        $this->db->tx(function () use ($row, $site, $lang, $values): void {
            if ($row['doc_id'] !== null) {
                $id = (int) $row['doc_id'];
                $this->db->exec('UPDATE search_doc SET publication_id = ?, path = ?, kind = ?, title = ?, body = ?, title_terms = ?, terms = ?, indexed_at = ?, embedded_at = NULL WHERE id = ?',
                    [...$values, $id]);
                // its passages were of the text it had
                $this->db->exec('DELETE FROM search_chunk WHERE doc_id = ?', [$id]);
            } else {
                $id = $this->db->insert('INSERT INTO search_doc (publication_id, path, kind, title, body, title_terms, terms, indexed_at, site_id, item_id, lang)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$values, $site->id, (int) $row['item_id'], $lang]);
            }
            if ($this->db->driver === 'sqlite') {
                $this->db->exec('DELETE FROM search_title WHERE rowid = ?', [$id]);
                $this->db->exec('DELETE FROM search_terms WHERE rowid = ?', [$id]);
                $this->db->exec('INSERT INTO search_title (rowid, title_terms) VALUES (?, ?)', [$id, $values[5]]);
                $this->db->exec('INSERT INTO search_terms (rowid, terms) VALUES (?, ?)', [$id, $values[6]]);
            }
        });
    }

    private function remove(int $id): void
    {
        $this->db->tx(function () use ($id): void {
            if ($this->db->driver === 'sqlite') {
                $this->db->exec('DELETE FROM search_title WHERE rowid = ?', [$id]);
                $this->db->exec('DELETE FROM search_terms WHERE rowid = ?', [$id]);
            }
            $this->db->exec('DELETE FROM search_chunk WHERE doc_id = ?', [$id]);
            $this->db->exec('DELETE FROM search_doc WHERE id = ?', [$id]);
        });
    }

    /**
     * The documents of a site that match a query, best first: id => score. $lang null searches every language.
     * @return array<int,float>
     */
    public function rank(Site $site, ?string $lang, string $query): array
    {
        $stems = array_values(array_unique(array_filter(Text::terms($query, $lang ?? $site->defaultLanguage), fn ($s) => mb_strlen($s) >= 2)));
        if ($stems === []) {
            return [];
        }
        $stems = array_slice($stems, 0, 16);
        if ($this->db->driver === 'mysql') {
            $q = implode(' ', $stems);
            $scope = $lang === null ? '' : ' AND lang = ?';
            $rows = $this->db->all('SELECT id, kind, MATCH(title_terms) AGAINST(?) * ' . self::TITLE_WEIGHT . ' + MATCH(terms) AGAINST(?) AS score FROM search_doc
                WHERE site_id = ?' . $scope . ' AND (MATCH(terms) AGAINST(?) OR MATCH(title_terms) AGAINST(?)) ORDER BY score DESC, id LIMIT ' . self::CANDIDATES,
                array_merge([$q, $q, $site->id], $lang === null ? [] : [$lang], [$q, $q]));
            return self::boosted($site, array_map(fn ($r) => [(int) $r['id'], (string) $r['kind'], (float) $r['score']], $rows));
        }
        // FTS5: bm25() is lower for a better match
        $match = implode(' OR ', array_map(fn ($s) => '"' . str_replace('"', '', $s) . '"', $stems));
        $scores = [];
        foreach (['search_terms' => 1.0, 'search_title' => self::TITLE_WEIGHT] as $table => $weight) {
            $rows = $this->db->all("SELECT f.rowid AS id, d.kind, bm25({$table}) AS rank FROM {$table} f JOIN search_doc d ON d.id = f.rowid
                WHERE {$table} MATCH ? AND d.site_id = ?" . ($lang === null ? '' : ' AND d.lang = ?') . ' ORDER BY rank LIMIT ' . self::CANDIDATES,
                array_merge([$match, $site->id], $lang === null ? [] : [$lang]));
            foreach ($rows as $r) {
                $scores[(int) $r['id']] = [(int) $r['id'], (string) $r['kind'], ($scores[(int) $r['id']][2] ?? 0.0) - (float) $r['rank'] * $weight];
            }
        }
        return self::boosted($site, array_values($scores));
    }

    /**
     * Scores weighed by the kind of each page (site.json search.boost, kind => factor, 1 by default), best first.
     * @param list<array{int,string,float}> $rows id, kind, score
     * @return array<int,float>
     */
    private static function boosted(Site $site, array $rows): array
    {
        $boost = (array) (self::declared($site)['boost'] ?? []);
        $scores = [];
        foreach ($rows as [$id, $kind, $score]) {
            $scores[$id] = $score * (is_numeric($boost[$kind] ?? null) ? (float) $boost[$kind] : 1.0);
        }
        arsort($scores);
        return array_slice($scores, 0, self::CANDIDATES, true);
    }

    /**
     * A page of results: the documents' titles, addresses and a passage around the words found, with the words marked.
     * @return array{query:string, total:int, page:int, pages:int, per_page:int, wider:bool, results:list<array<string,mixed>>}
     */
    public function search(Site $site, ?string $lang, string $query, int $page = 1, int $perPage = 10, string $client = ''): array
    {
        $query = trim(mb_substr($query, 0, 200));
        $perPage = max(1, min(50, $perPage));
        $passages = [];
        $ranked = $query === '' ? [] : $this->fused($site, $lang, $query, $client, $passages);
        // nothing in the reader's language: the other languages of the site, said so to the reader (wider)
        $wider = $ranked === [] && $query !== '' && $lang !== null && count($site->languages) > 1;
        if ($wider) {
            $ranked = $this->fused($site, null, $query, $client, $passages);
            $wider = $ranked !== [];
        }
        $total = count($ranked);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $ids = array_slice(array_keys($ranked), ($page - 1) * $perPage, $perPage);
        $docs = [];
        if ($ids !== []) {
            $rows = $this->db->all('SELECT id, lang, path, kind, title, body FROM search_doc WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
            $docs = array_column($rows, null, 'id');
        }
        $stems = array_values(array_unique(Text::terms($query, $lang ?? $site->defaultLanguage)));
        $results = [];
        foreach ($ids as $id) {
            $d = $docs[$id] ?? null;
            if ($d === null) {
                continue;
            }
            // a page found by its meaning and not by the words: the passage nearest in meaning, without its title
            $body = (string) $d['body'];
            $pattern = self::pattern($stems);
            if (isset($passages[$id]) && ($pattern === null || !preg_match($pattern, $body))) {
                $body = (string) preg_replace('~^' . preg_quote((string) $d['title'], '~') . '\.\n~u', '', $passages[$id]);
            }
            $results[] = ['title' => (string) $d['title'], 'title_html' => self::mark((string) $d['title'], $stems), 'path' => (string) $d['path'],
                'url' => $site->url((string) $d['path']), 'lang' => (string) $d['lang'], 'kind' => (string) $d['kind'],
                'snippet' => self::snippet($body, $stems), 'score' => round($ranked[$id], 6)];
        }
        return ['query' => $query, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'wider' => $wider, 'results' => $results];
    }

    /**
     * The pages found by words and, with a Meaning, by meaning, merged by reciprocal rank fusion (1 / (60 + rank) from each
     * order) and weighed by kind; $passages gets the passage nearest in meaning of each page found so.
     * @return array<int,float>
     */
    private function fused(Site $site, ?string $lang, string $query, string $client, array &$passages): array
    {
        $words = $this->rank($site, $lang, $query);
        $near = $this->meaning?->nearest($site, $lang, $query, $client) ?? ['docs' => [], 'passages' => []];
        if ($near['docs'] === []) {
            return $words;
        }
        $passages = $near['passages'] + $passages;
        $kinds = array_column($this->db->all('SELECT id, kind FROM search_doc WHERE id IN (' . implode(',', array_map('intval', array_keys($near['docs']))) . ')'), 'kind', 'id');
        $meaning = self::boosted($site, array_map(fn ($id, $similarity) => [(int) $id, (string) ($kinds[$id] ?? ''), $similarity], array_keys($near['docs']), $near['docs']));
        $scores = [];
        foreach ([$words, $meaning] as $order) {
            $rank = 0;
            foreach (array_keys($order) as $id) {
                $scores[$id] = ($scores[$id] ?? 0.0) + 1 / (60 + ++$rank);
            }
        }
        arsort($scores);
        return array_slice($scores, 0, self::CANDIDATES, true);
    }

    /** @return array{title:string, path:string, url:string, lang:string, kind:string, text:string}|null what the index holds of a page */
    public function read(Site $site, string $path): ?array
    {
        $d = $this->db->one('SELECT lang, path, kind, title, body FROM search_doc WHERE site_id = ? AND path = ?', [$site->id, $path]);
        return $d === null ? null : ['title' => (string) $d['title'], 'path' => (string) $d['path'], 'url' => $site->url((string) $d['path']),
            'lang' => (string) $d['lang'], 'kind' => (string) $d['kind'], 'text' => (string) $d['body']];
    }

    /** A pattern that finds the words of a text whose stem is one of these: Snowball and the Belarusian stems are prefixes. */
    private static function pattern(array $stems): ?string
    {
        $stems = array_filter($stems, fn ($s) => mb_strlen($s) >= 2);
        if ($stems === []) {
            return null;
        }
        usort($stems, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $alts = array_map(fn ($s) => str_replace('е', '[её]', preg_quote($s, '~')), $stems);
        return '~(?<![\p{L}\p{N}])(?:' . implode('|', $alts) . ')[\p{L}\p{N}]*~iu';
    }

    /** Text as HTML, with the words of the query marked. */
    public static function mark(string $text, array $stems): string
    {
        $pattern = self::pattern($stems);
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $pattern === null ? $html : (string) preg_replace($pattern, '<mark>$0</mark>', $html);
    }

    /** A passage of about $length characters around the first word found, as HTML with the words marked. */
    public static function snippet(string $body, array $stems, int $length = 240): string
    {
        $pattern = self::pattern($stems);
        $at = 0;
        if ($pattern !== null && preg_match($pattern, $body, $m, PREG_OFFSET_CAPTURE)) {
            $at = mb_strlen(substr($body, 0, (int) $m[0][1]));
        }
        $start = max(0, $at - (int) ($length / 3));
        $text = mb_substr($body, $start, $length);
        if ($start > 0) {
            $text = '… ' . preg_replace('~^\S*\s~u', '', $text);
        }
        if ($start + $length < mb_strlen($body)) {
            $text = preg_replace('~\s\S*$~u', '', $text) . ' …';
        }
        return self::mark(str_replace("\n", ' ', $text), $stems);
    }
}
