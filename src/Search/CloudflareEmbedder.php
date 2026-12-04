<?php
declare(strict_types=1);

namespace Ramonak\Search;

/**
 * Vectors by a model of Cloudflare Workers AI (@cf/baai/bge-m3 by default: many languages, one space for all of them),
 * configured in shared/config.php as search_embeddings => [provider => cloudflare, account, key, model]. The site's
 * server sends the texts; no visitor's address or cookie goes with them.
 */
final class CloudflareEmbedder implements Embedder
{
    public function __construct(private string $account, private string $key, private string $model = '@cf/baai/bge-m3') {}

    public function model(): string
    {
        return $this->model;
    }

    public function embed(array $texts, int $timeout = 30): array
    {
        if ($texts === []) {
            return [];
        }
        $ch = curl_init('https://api.cloudflare.com/client/v4/accounts/' . rawurlencode($this->account) . '/ai/run/' . $this->model);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min(5, $timeout), CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['text' => array_values($texts)], JSON_UNESCAPED_UNICODE)]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = json_decode((string) $raw, true)['result']['data'] ?? null;
        if ($status !== 200 || !is_array($data) || count($data) !== count($texts)) {
            throw new \RuntimeException("Workers AI answered {$status}");
        }
        return array_map(fn ($v) => array_map('floatval', (array) $v), $data);
    }
}
