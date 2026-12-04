<?php
declare(strict_types=1);

namespace Ramonak\Search;

use Ramonak\Content\Routes;
use Ramonak\Http\Request;
use Ramonak\Http\Response;
use Ramonak\OperationError;
use Ramonak\Site;

/**
 * The search of a site as a tool for agents: a Model Context Protocol server over Streamable HTTP at /_ramonak/mcp,
 * stateless and read-only, answering JSON. Two tools: search_site (the visitors' search) and read_page (the text of a
 * published page). An agent sees what a visitor sees, nothing more.
 */
final class Mcp
{
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function __construct(private Index $index) {}

    public function handle(Request $request, Site $site): Response
    {
        $cors = ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Headers' => 'Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id',
            'Access-Control-Allow-Methods' => 'POST, OPTIONS'];
        if ($request->method === 'OPTIONS') {
            return new Response(204, '', $cors);
        }
        if ($request->method !== 'POST') {
            // no stream of messages from the server: it only answers
            return new Response(405, '', ['Allow' => 'POST, OPTIONS'] + $cors);
        }
        $message = json_decode($request->body, true);
        if (!is_array($message) || array_is_list($message)) {
            return self::with(Response::json(self::error(null, -32700, 'One JSON-RPC message is expected')), $cors);
        }
        if (!isset($message['id'])) {
            // a notification (initialized, cancelled): accepted, nothing to answer
            return new Response(202, '', $cors);
        }
        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        try {
            $result = match ((string) ($message['method'] ?? '')) {
                'initialize' => $this->initialize($site, $params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools($site)],
                'tools/call' => $this->call($site, $params, $request->client),
                default => throw new \DomainException('Method not found', -32601),
            };
        } catch (\DomainException $e) {
            return self::with(Response::json(self::error($id, $e->getCode() ?: -32602, $e->getMessage())), $cors);
        }
        return self::with(Response::json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]), $cors);
    }

    private static function with(Response $response, array $headers): Response
    {
        $response->headers += $headers;
        return $response;
    }

    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function initialize(Site $site, array $params): array
    {
        $asked = (string) ($params['protocolVersion'] ?? '');
        $name = $site->name($site->defaultLanguage);
        return [
            'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => $site->primaryDomain(), 'title' => $name, 'version' => '1'],
            'instructions' => "Search and read the published pages of {$name} (https://{$site->primaryDomain()}). Languages: "
                . implode(', ', array_keys($site->languages)) . '. Cite the page URLs you use.',
        ];
    }

    private function tools(Site $site): array
    {
        $langs = array_map('strval', array_keys($site->languages));
        $readOnly = ['readOnlyHint' => true, 'openWorldHint' => false];
        return [
            ['name' => 'search_site', 'title' => 'Search the site',
                'description' => 'Find published pages of ' . $site->primaryDomain() . ' by words in any of their forms and, where the site has it, by meaning. Returns titles, URLs and a passage of each.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'What to look for, in words of the site\'s languages'],
                    'lang' => ['type' => 'string', 'enum' => $langs, 'description' => 'Only pages in this language; every language when left out'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10],
                ], 'required' => ['query']], 'annotations' => $readOnly],
            ['name' => 'read_page', 'title' => 'Read a page',
                'description' => 'The title and full text of a published page of ' . $site->primaryDomain() . ', by its URL or path.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'url' => ['type' => 'string', 'description' => 'The page\'s URL on this site, or its path such as /ru/contacts'],
                ], 'required' => ['url']], 'annotations' => $readOnly],
        ];
    }

    private function call(Site $site, array $params, string $client = ''): array
    {
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        switch ((string) ($params['name'] ?? '')) {
            case 'search_site':
                $query = trim((string) ($args['query'] ?? ''));
                if ($query === '') {
                    throw new \DomainException('query is required', -32602);
                }
                $lang = isset($args['lang']) && isset($site->languages[(string) $args['lang']]) ? (string) $args['lang'] : null;
                $found = $this->index->search($site, $lang, $query, 1, max(1, min(20, (int) ($args['limit'] ?? 10))), $client);
                $results = array_map(fn ($r) => ['title' => $r['title'], 'url' => $r['url'], 'lang' => $r['lang'],
                    'passage' => html_entity_decode(strip_tags($r['snippet']), ENT_QUOTES | ENT_HTML5, 'UTF-8')], $found['results']);
                $data = ['query' => $found['query'], 'total' => $found['total'], 'results' => $results];
                return ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
                    'structuredContent' => $data];
            case 'read_page':
                $url = trim((string) ($args['url'] ?? ''));
                $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
                $host = parse_url($url, PHP_URL_HOST);
                if ($path === '' || ($host !== null && !isset($site->domains[strtolower((string) $host)]))) {
                    return self::toolError('Not a page of ' . $site->primaryDomain() . ': ' . $url);
                }
                try {
                    $path = Routes::normalize(rawurldecode($path));
                } catch (OperationError) {
                    return self::toolError('No such page: ' . $url);
                }
                $page = $this->index->read($site, $path);
                if ($page === null) {
                    return self::toolError('No published page at ' . $path . '. Find pages with search_site.');
                }
                return ['content' => [['type' => 'text', 'text' => $page['title'] . "\n" . $page['url'] . "\n\n" . $page['text']]], 'structuredContent' => $page];
            default:
                throw new \DomainException('Unknown tool', -32602);
        }
    }

    private static function toolError(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }
}
