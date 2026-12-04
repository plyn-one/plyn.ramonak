<?php
declare(strict_types=1);

namespace Ramonak\Search;

use Ramonak\Db;
use Ramonak\Site;

/**
 * The search by meaning: every document of the search cut into passages, each with the vector a model gives its meaning
 * (an Embedder), and a query found by the passages nearest to its own vector, in any words and, with a model of many
 * languages, in any language. Filled by embed() in jobs:run after the index; a document whose text changed loses its
 * passages until then. A query's vector is kept, so a query asked again costs nothing; a model asked too often (per
 * address and minute, per day for the site) leaves the query to the search by words.
 */
final class Meaning
{
    public const PASSAGE = 700;
    public const PASSAGES = 60;
    private const BATCH = 24;

    /**
     * @param array{min_similarity?:float, within?:float, per_minute?:int, daily_queries?:int} $limits
     */
    public function __construct(private Db $db, private Embedder $embedder, private array $limits = []) {}

    /** The passages of a document: its text in pieces of about PASSAGE characters, each led by the title it belongs to. */
    public static function passages(string $title, string $body): array
    {
        $pieces = [];
        $current = '';
        foreach (preg_split('~\n+~u', trim($body)) ?: [] as $paragraph) {
            foreach (self::cut(trim($paragraph)) as $piece) {
                if ($piece === '') {
                    continue;
                }
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 1 > self::PASSAGE) {
                    $pieces[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $piece : $current . "\n" . $piece;
            }
        }
        if ($current !== '') {
            $pieces[] = $current;
        }
        $title = trim($title);
        $pieces = $pieces === [] ? [''] : array_slice($pieces, 0, self::PASSAGES);
        return array_map(fn ($p) => trim($title . ($title !== '' && $p !== '' ? ".\n" : '') . $p), $pieces);
    }

    /** @return list<string> a paragraph longer than a passage, cut at the ends of its sentences, else at a space */
    private static function cut(string $paragraph): array
    {
        if (mb_strlen($paragraph) <= self::PASSAGE) {
            return [$paragraph];
        }
        $out = [];
        $current = '';
        foreach (preg_split('~(?<=[.!?…])\s+~u', $paragraph) ?: [] as $sentence) {
            while (mb_strlen($sentence) > self::PASSAGE) {
                $at = mb_strrpos(mb_substr($sentence, 0, self::PASSAGE), ' ') ?: self::PASSAGE;
                $out[] = trim(($current !== '' ? $current . ' ' : '') . mb_substr($sentence, 0, $at));
                $current = '';
                $sentence = trim(mb_substr($sentence, $at));
            }
            if ($current !== '' && mb_strlen($current) + mb_strlen($sentence) + 1 > self::PASSAGE) {
                $out[] = $current;
                $current = '';
            }
            $current = $current === '' ? $sentence : $current . ' ' . $sentence;
        }
        if ($current !== '') {
            $out[] = $current;
        }
        return $out;
    }

    /**
     * Gives passages and their vectors to up to $limit documents that have none for their current text.
     * @return array{embedded:int, passages:int, error?:string}
     */
    public function embed(int $limit = 20): array
    {
        $done = ['embedded' => 0, 'passages' => 0];
        foreach ($this->db->all('SELECT id, site_id, lang, title, body FROM search_doc WHERE embedded_at IS NULL ORDER BY id LIMIT ' . max(1, $limit)) as $doc) {
            $passages = self::passages((string) $doc['title'], (string) $doc['body']);
            try {
                $vectors = [];
                foreach (array_chunk($passages, self::BATCH) as $batch) {
                    array_push($vectors, ...$this->embedder->embed($batch));
                }
            } catch (\Throwable $e) {
                // the model is away or refuses: the rest waits for the next run
                return $done + ['error' => $e->getMessage()];
            }
            $this->db->tx(function () use ($doc, $passages, $vectors): void {
                $this->db->exec('DELETE FROM search_chunk WHERE doc_id = ?', [$doc['id']]);
                foreach ($passages as $i => $text) {
                    $this->db->exec('INSERT INTO search_chunk (doc_id, site_id, lang, text, embedding) VALUES (?, ?, ?, ?, ' . $this->fromParam() . ')',
                        [$doc['id'], $doc['site_id'], $doc['lang'], $text, $this->encode($vectors[$i])]);
                }
                $this->db->exec('UPDATE search_doc SET embedded_at = ? WHERE id = ?', [$this->db->now(), $doc['id']]);
            });
            $done['embedded']++;
            $done['passages'] += count($passages);
        }
        return $done;
    }

    /**
     * The documents nearest in meaning to a query, best first, with the passage that is nearest: [docs: id => similarity,
     * passages: id => text]. Empty when the query's vector cannot be had (the model away, a limit reached).
     * @return array{docs:array<int,float>, passages:array<int,string>}
     */
    public function nearest(Site $site, ?string $lang, string $query, string $client = '', int $k = 300): array
    {
        $vector = $this->queryVector($query, $client);
        if ($vector === null) {
            return ['docs' => [], 'passages' => []];
        }
        $scope = 'site_id = ?' . ($lang === null ? '' : ' AND lang = ?');
        $params = $lang === null ? [$site->id] : [$site->id, $lang];
        if ($this->db->vectors()) {
            $rows = $this->db->all("SELECT doc_id, text, VEC_DISTANCE_COSINE(embedding, VEC_FromText(?)) AS distance FROM search_chunk WHERE {$scope}
                ORDER BY distance LIMIT " . max(1, $k), [json_encode($vector), ...$params]);
            $rows = array_map(fn ($r) => ['doc_id' => (int) $r['doc_id'], 'text' => (string) $r['text'], 'similarity' => 1 - (float) $r['distance']], $rows);
        } else {
            // no vector type: every passage of the site compared here, enough for a small site and for tests
            $rows = [];
            foreach ($this->db->all("SELECT doc_id, text, embedding FROM search_chunk WHERE {$scope}", $params) as $r) {
                $rows[] = ['doc_id' => (int) $r['doc_id'], 'text' => (string) $r['text'], 'similarity' => self::cosine($vector, $this->decode($r['embedding']))];
            }
            usort($rows, fn ($a, $b) => $b['similarity'] <=> $a['similarity']);
            $rows = array_slice($rows, 0, $k);
        }
        // a model's similarities lie close together: a page counts when it is near enough by itself and not far behind the best
        $best = $rows === [] ? 0.0 : max(array_column($rows, 'similarity'));
        $min = max((float) ($this->limits['min_similarity'] ?? 0.5), $best - (float) ($this->limits['within'] ?? 0.08));
        $docs = [];
        $passages = [];
        foreach ($rows as $r) {
            if ($r['similarity'] < $min || isset($docs[$r['doc_id']])) {
                continue;
            }
            $docs[$r['doc_id']] = $r['similarity'];
            $passages[$r['doc_id']] = $r['text'];
        }
        return ['docs' => $docs, 'passages' => $passages];
    }

    /** @return list<float>|null a query's vector: kept from before, else asked of the model within the limits */
    private function queryVector(string $query, string $client): ?array
    {
        $query = mb_strtolower(trim((string) preg_replace('~\s+~u', ' ', $query)));
        if ($query === '') {
            return null;
        }
        $hash = hash('sha256', $this->embedder->model() . "\n" . $query);
        $kept = $this->db->one('SELECT ' . $this->toText('embedding') . ' AS embedding FROM search_query WHERE hash = ?', [$hash]);
        if ($kept !== null) {
            $this->db->exec('UPDATE search_query SET used_at = ? WHERE hash = ?', [$this->db->now(), $hash]);
            return $this->decode($kept['embedding']);
        }
        $now = $this->db->now();
        $minute = 'm:' . hash('sha256', $client . "\n" . intdiv($now, 60));
        if (!$this->take($minute, (int) ($this->limits['per_minute'] ?? 20), $now + 120)
            || !$this->take('d:' . gmdate('Y-m-d', $now), (int) ($this->limits['daily_queries'] ?? 3000), $now + 2 * 86400)) {
            return null;
        }
        try {
            // a visitor waits for this one: a model slower than a few seconds leaves the query to the words
            $vector = $this->embedder->embed([$query], 3)[0] ?? null;
        } catch (\Throwable) {
            return null;
        }
        if ($vector === null) {
            return null;
        }
        $this->db->exec('DELETE FROM search_query WHERE hash = ?', [$hash]);
        $this->db->exec('INSERT INTO search_query (hash, embedding, used_at) VALUES (?, ' . $this->fromParam() . ', ?)', [$hash, $this->encode($vector), $now]);
        return $vector;
    }

    /** Counts one more use of a limit; false when it is used up. Old counters are removed as they pass. */
    private function take(string $key, int $limit, int $until): bool
    {
        $now = $this->db->now();
        if (random_int(0, 50) === 0) {
            $this->db->exec('DELETE FROM search_quota WHERE until_at < ?', [$now]);
            $this->db->exec('DELETE FROM search_query WHERE used_at < ?', [$now - 90 * 86400]);
        }
        $row = $this->db->one('SELECT n FROM search_quota WHERE quota_key = ? AND until_at >= ?', [$key, $now]);
        if ($row === null) {
            $this->db->exec('DELETE FROM search_quota WHERE quota_key = ?', [$key]);
            $this->db->exec('INSERT INTO search_quota (quota_key, n, until_at) VALUES (?, 1, ?)', [$key, $until]);
            return $limit > 0;
        }
        if ((int) $row['n'] >= $limit) {
            return false;
        }
        $this->db->exec('UPDATE search_quota SET n = n + 1 WHERE quota_key = ?', [$key]);
        return true;
    }

    private function fromParam(): string
    {
        return $this->db->vectors() ? 'VEC_FromText(?)' : '?';
    }

    private function toText(string $column): string
    {
        return $this->db->vectors() ? "VEC_ToText({$column})" : $column;
    }

    private function encode(array $vector): string
    {
        return $this->db->vectors() ? json_encode(array_map('floatval', $vector)) : pack('g*', ...$vector);
    }

    /** @return list<float> */
    private function decode(mixed $stored): array
    {
        $stored = (string) $stored;
        return $this->db->vectors() || str_starts_with($stored, '[') ? array_map('floatval', (array) json_decode($stored, true)) : array_values(unpack('g*', $stored) ?: []);
    }

    private static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        foreach ($a as $i => $x) {
            $y = $b[$i] ?? 0.0;
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }
        return $na > 0 && $nb > 0 ? $dot / sqrt($na * $nb) : 0.0;
    }
}
