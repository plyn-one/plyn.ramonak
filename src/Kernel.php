<?php
declare(strict_types=1);

namespace Ramonak;

use Ramonak\Bridge\Bridge;
use Ramonak\Content\Content;
use Ramonak\Content\Publication;
use Ramonak\Content\Routes;
use Ramonak\Forms\Forms;
use Ramonak\Forms\Mailer;
use Ramonak\Forms\Notify;
use Ramonak\Http\Request;
use Ramonak\Http\Response;
use Ramonak\Jobs\IndexNow;
use Ramonak\Jobs\MessagesTranslator;
use Ramonak\Jobs\Queue;
use Ramonak\Jobs\Translate;
use Ramonak\Jobs\Translator;
use Ramonak\Media\AvifCodec;
use Ramonak\Media\Codec;
use Ramonak\Media\Icons;
use Ramonak\Media\Images;
use Ramonak\Media\Social;
use Ramonak\Media\Videos;
use Ramonak\Operation\Operations;
use Ramonak\Render\NotFound;
use Ramonak\Render\PageCache;
use Ramonak\Render\Renderer;
use Ramonak\Render\Feed;
use Ramonak\Render\Sitemap;
use Ramonak\Render\TemplateWatch;
use Ramonak\Search\CloudflareEmbedder;
use Ramonak\Search\Embedder;
use Ramonak\Search\Index;
use Ramonak\Search\Meaning;
use Ramonak\Search\Mcp;
use Ramonak\Stats\Collect;
use Ramonak\Stats\Direct;
use Ramonak\Stats\Matomo;
use Ramonak\Stats\Stats;
use Ramonak\Vynik\Pass;
use Ramonak\Vynik\Vynik;

/**
 * The kernel: reads the installation's configuration, composes the parts, and answers one request. A published page it
 * renders is written as a built file, which the web server sends by itself from then on.
 */
final class Kernel
{
    public readonly Db $db;
    public readonly Sites $sites;
    public readonly Content $content;
    public readonly Publication $publication;
    public readonly Routes $routes;
    public readonly PageCache $cache;
    public readonly Queue $queue;
    public readonly TemplateWatch $templates;
    public readonly Operations $operations;
    /** the search of the sites that declare it (site.json search), kept in step with publications by jobs:run */
    public readonly Index $search;
    /** the images of the media library as pages get them; null without a media directory */
    public readonly ?Images $images;
    /** videos of YouTube in pages: a cover and a link until the visitor presses play */
    public readonly Videos $videos;
    /** the Content-Security-Policy of the sites (config csp, site.json csp) */
    public readonly Csp $csp;
    /** the statistics of the sites, from the web server's access log (config stats) or from their own pages ($direct) */
    public readonly Stats $stats;
    /** the visits the pages of a site tell of themselves (site.json visits) */
    public readonly Direct $direct;
    /** the visits a Matomo of the owner is told of (site.json matomo, config matomo) */
    public readonly Matomo $matomo;
    /** @var (\Closure(string):?string)|null a stand-in for fetching a URL (covers of videos), for tests */
    public ?\Closure $fetch = null;
    private ?Renderer $renderer = null;
    private ?Vynik $vynik = null;
    private ?Translator $translator;
    /** @var (callable(array):string)|null a stand-in for the IndexNow job, for tests */
    public $indexNow = null;
    /** @var Mailer|null a stand-in for the configured mail, for tests */
    public ?Mailer $mailer = null;

    public function __construct(public readonly Config $config, ?Translator $translator = null, ?Codec $codec = null, ?Embedder $embedder = null)
    {
        $db = $config->require('database');
        $this->db = new Db((string) $db['dsn'], $db['user'] ?? null, $db['password'] ?? null, $db['ssl_ca'] ?? null, (bool) ($db['persistent'] ?? false));
        $var = (string) $config->require('var_dir');
        $this->sites = new Sites($this->db, (string) $config->require('sites_dir'), $var);
        $this->content = new Content($this->db);
        $this->publication = new Publication($this->db);
        $this->routes = new Routes($this->db);
        $this->cache = new PageCache($this->db, (string) $config->require('cache_dir'));
        $this->queue = new Queue($this->db);
        $this->csp = new Csp($config->get('csp'), dirname(__DIR__) . '/templates', $config->get('trusted_types', true));
        // built pages hold the meta of their styles: a change of a site's policy makes them out of date as a template's does
        $this->templates = new TemplateWatch($this->db, $this->sites, $this->cache, $var, dirname(__DIR__) . '/templates',
            fn (Site $site): string => $this->csp->signature($site));
        $mediaDir = (string) $config->get('media_dir', '');
        $codec ??= AvifCodec::usable() ? new AvifCodec() : null;
        $quality = (int) $config->get('media_quality', 55);
        $this->images = $mediaDir !== '' ? new Images($this->db, $mediaDir, $codec, $quality) : null;
        $this->operations = new Operations($this->db, $this->content, $this->publication, $this->routes, $this->cache, $this->queue, $config->experimental(), $mediaDir, $codec, $quality);
        $this->search = new Index($this->db, $this->sites, $this->meaning($embedder));
        $this->stats = new Stats($this->db, (array) $config->get('stats', []),
            (string) $config->get('forms_salt', hash('sha256', $var . 'stats')));
        $this->operations->stats = $this->stats;
        $this->direct = new Direct($this->db, $this->stats, $this->routes, $var);
        $this->matomo = new Matomo($this->db, (array) $config->get('matomo', []));
        $this->videos = new Videos($this->db, $this->queue, fn (string $url): ?string => ($this->fetch ?? self::fetch(...))($url));
        $this->translator = $translator ?? $this->configuredTranslator();
    }

    /**
     * The search by meaning, with the model of search_embeddings in shared/config.php: [provider => cloudflare, account,
     * key or key_file, model?, limits? => [min_similarity, per_minute, daily_queries]]; none without a key.
     */
    private function meaning(?Embedder $embedder): ?Meaning
    {
        $c = $this->config->get('search_embeddings');
        $c = is_array($c) ? $c : [];
        if ($embedder === null) {
            $file = (string) ($c['key_file'] ?? '');
            $key = (string) ($c['key'] ?? ($file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : ''));
            if ($key === '' || empty($c['account'])) {
                return null;
            }
            $embedder = new CloudflareEmbedder((string) $c['account'], $key, (string) ($c['model'] ?? '@cf/baai/bge-m3'));
        }
        return new Meaning($this->db, $embedder, (array) ($c['limits'] ?? []));
    }

    private function configuredTranslator(): ?Translator
    {
        $t = $this->config->get('translator');
        return is_array($t) && !empty($t['url']) && !empty($t['key'])
            ? new MessagesTranslator((string) $t['url'], (string) $t['key'], (string) ($t['model'] ?? 'claude-sonnet-5-5')) : null;
    }

    /**
     * The statistics brought up to the access log: new visits, the sums of the days they changed and, once a day, visits
     * past keep_days removed. One run at a time; null when no log is configured and no site tells its visits itself, or
     * another run holds the lock.
     */
    public function collectStats(): ?array
    {
        $telling = array_values(array_filter(array_map(fn (string $key) => $this->sites->byKey($key), $this->sites->keys()),
            fn (?Site $site): bool => $site !== null && Direct::declared($site)));
        if (!$this->stats->configured() && $telling === []) {
            return null;
        }
        $var = (string) $this->config->require('var_dir');
        $lock = fopen($var . '/stats.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            $result = $this->stats->configured() ? (new Collect($this->db, $this->sites, $this->stats))->run() : [];
            if (($told = $this->matomo->tell($telling)) > 0) {
                $result['matomo_told'] = $told;
            }
            $this->direct->forget($telling);
            $result['days_summed'] = $this->stats->aggregate();
            $mark = $var . '/stats-expired';
            if (!is_file($mark) || filemtime($mark) < time() - 86400) {
                touch($mark);
                $result['visits_expired'] = $this->stats->expire();
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The statistics' own pages, vynik.<domain of a site> (config vynik, the sites' bridge keys). */
    public function vynik(): Vynik
    {
        return $this->vynik ??= new Vynik($this->db, $this->stats, (array) $this->config->get('bridge', []), (array) $this->config->get('vynik', []),
            dirname(__DIR__) . '/templates/vynik');
    }

    /**
     * Asks each site's Klucnik again which members of its open vynik sessions may still enter (Sessions::recheck), and
     * ends the sessions of those it no longer allows.
     * @param (callable(string, list<string>):?list<string>)|null $ask a stand-in for Klucnik (site key, members), for tests
     * @return array<string,array<string,mixed>> per site
     */
    public function recheckVynik(?callable $ask = null): array
    {
        $done = [];
        foreach ($this->sites->keys() as $key) {
            $site = $this->sites->byKey($key);
            $klucnik = $site === null ? null : $this->vynik()->klucnik($site);
            $bridgeKey = (string) (((array) $this->config->get('bridge', []))[$key] ?? '');
            if ($site === null || $klucnik === null || strlen($bridgeKey) < 32) {
                continue;
            }
            $done[$key] = $this->vynik()->sessions()->recheck($site, fn (array $members): ?array => $ask !== null ? $ask($key, $members)
                : self::askKlucnik($klucnik, $bridgeKey, $key, $members));
        }
        return $done;
    }

    /** @return list<string>|null the members Klucnik still lets into the site's statistics, or null when it gave no answer */
    private static function askKlucnik(string $klucnik, string $key, string $site, array $members): ?array
    {
        $body = (string) json_encode(['site' => $site, 'members' => $members], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $time = time();
        $context = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 20, 'ignore_errors' => true, 'content' => $body,
            'header' => "Content-Type: application/json\r\nX-Ramonak-Time: {$time}\r\nX-Ramonak-Signature: " . Pass::checkSignature($key, $time, $body) . "\r\n"]]);
        $answer = @file_get_contents($klucnik . '/git/vynik/check', false, $context);
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);
        $status = is_array($headers) && is_string($headers[0] ?? null) ? $headers[0] : '';
        $data = is_string($answer) && preg_match('~^HTTP/\S+ 200~', $status) ? json_decode($answer, true) : null;
        return is_array($data) && is_array($data['allowed'] ?? null) ? array_values(array_filter($data['allowed'], 'is_string')) : null;
    }

    public function migrate(): array
    {
        return (new Migrator($this->db, dirname(__DIR__) . '/migrations'))->migrate();
    }

    /** @return array<string,callable(array):string> */
    public function jobHandlers(): array
    {
        return [
            'translate' => new Translate($this->db, $this->sites, $this->content, $this->publication, $this->routes, $this->cache, $this->translator),
            'publish' => function (array $job): string {
                $site = $this->sites->byKey((string) $job['site']) ?? throw new \RuntimeException('no site ' . $job['site']);
                $done = $this->operations->run($site, new Operation\Actor((string) $job['by'], 'trusted', isset($job['agent']) ? (string) $job['agent'] . '/scheduled' : 'scheduled'),
                    'publication.publish', ['item' => $job['item'], 'lang' => $job['lang'], 'version' => $job['version']]);
                return 'published as publication ' . $done['publication'];
            },
            'form.notify' => new Notify($this->db, $this->sites, \Closure::fromCallable([$this, 'mailerFor'])),
            'video.cover' => fn (array $job): string => $this->videos->cover($job, function (int $siteId, string $bytes, string $alt): string {
                $site = $this->sites->byId($siteId);
                $added = $this->operations->run($site, new Operation\Actor('job', 'administrator'), 'media.add',
                    ['data_base64' => base64_encode($bytes)] + ($alt !== '' ? ['alt' => array_fill_keys(array_keys($site->languages), $alt)] : []));
                $this->cache->purgeSite($siteId); // the pages that show the video get its cover
                return (string) $added['path'];
            }),
            'indexnow' => $this->indexNow ?? new IndexNow($this->sites, (array) $this->config->get('indexnow', []), $this->config->experimental()),
        ];
    }

    /** The mail of a site: its own under mail.sites.<key>, else the installation's; null when none is configured. */
    public function mailerFor(string $site): ?Mailer
    {
        if ($this->mailer !== null) {
            return $this->mailer;
        }
        $mail = (array) $this->config->get('mail', []);
        $own = $mail['sites'][$site] ?? null;
        unset($mail['sites']);
        $c = is_array($own) ? $own : $mail;
        return isset($c['from']) ? Mailer::fromConfig($c) : null;
    }

    /** The body of a URL fetched by the server, or null: covers and titles of videos. */
    private static function fetch(string $url): ?string
    {
        $context = stream_context_create(['http' => ['timeout' => 15, 'user_agent' => 'Ramonak', 'ignore_errors' => false]]);
        $body = @file_get_contents($url, false, $context);
        return $body === false ? null : $body;
    }

    private function renderer(): Renderer
    {
        return $this->renderer ??= new Renderer($this->db, $this->publication, $this->routes, (string) $this->config->require('var_dir'),
            $this->config->experimental(), (bool) $this->config->get('template_auto_reload', false), null, $this->images, $this->videos,
            // the document root, where a page's Prastora core lies: public_dir, else the folder of the built pages' cache_dir
            new \Ramonak\Render\FirstPaint((string) $this->config->get('public_dir', dirname((string) $this->config->require('cache_dir')))), $this->csp, $this->social());
    }

    /** The pictures social networks show with a link to a page. */
    private function social(): Social
    {
        return new Social((string) $this->config->get('public_dir', dirname((string) $this->config->require('cache_dir'))), (string) $this->config->require('var_dir'));
    }

    public function handle(Request $request): Response
    {
        $response = $this->respond($request);
        if ($this->config->experimental()) {
            $response->headers['X-Robots-Tag'] = 'noindex, nofollow';
        }
        foreach ($this->config->securityHeaders() as $name => $value) {
            // an answer that set one of them itself (vynik: no referrer at all) keeps its own
            $response->headers[$name] ??= $value;
        }
        // the same policy the web server gives the site's built pages (Htaccess)
        $site = $this->sites->byHost($request->host);
        if ($site !== null && ($csp = $this->csp->header($site)) !== null) {
            $response->headers[$csp[0]] = $csp[1];
        }
        return $response;
    }

    private function respond(Request $request): Response
    {
        if (($statsOf = Vynik::siteOf($this->sites, $request->host)) !== null) {
            if (!$request->https && $this->config->get('force_https', true)) {
                return Response::redirect('https://' . $request->host . $request->path);
            }
            // the site's own icons, which a browser asks for by itself and must not be answered with a login page
            if (in_array($request->path, Icons::PATHS, true)
                && ($icon = (new Icons((string) $this->config->require('var_dir')))->serve($statsOf, $request->path)) !== null) {
                return $icon;
            }
            return $this->vynik()->handle($request, $statsOf);
        }
        $site = $this->sites->byHost($request->host);
        if ($site === null) {
            return Response::text('No site at this address', 404);
        }
        if (!$request->https && $this->config->get('force_https', true)) {
            return Response::redirect('https://' . $request->host . $request->path . ($request->query !== '' ? '?' . $request->query : ''));
        }
        if (($site->domains[$request->host] ?? '') === 'alias') {
            return Response::redirect($site->url($request->path) . ($request->query !== '' ? '?' . $request->query : ''));
        }
        if ($this->images !== null && str_starts_with($request->path, '/media/w')) {
            // a smaller copy of a library image, made on its first request; the web server sends it by itself from then on
            return $this->images->serve($request->path) ?? Response::text('No such image', 404);
        }
        if ($request->path === '/_ramonak/api') {
            return (new Bridge($this->db, $this->operations, (array) $this->config->get('bridge', [])))->handle($request, $site);
        }
        if ($request->path === '/_ramonak/forms.js') {
            return new Response(200, (string) file_get_contents(__DIR__ . '/Forms/forms.js'),
                ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=604800']);
        }
        if ($request->path === '/_ramonak/clicks.js') {
            return new Response(200, (string) file_get_contents(__DIR__ . '/Stats/clicks.js'),
                ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=604800']);
        }
        if ($request->path === '/_ramonak/seen.js') {
            return new Response(200, (string) file_get_contents(__DIR__ . '/Stats/seen.js'),
                ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=604800']);
        }
        if ($request->path === '/_ramonak/seen' && Direct::declared($site)) {
            return new Response($request->method === 'POST' && $this->direct->seen($site, $request) ? 204 : 400, '', ['Cache-Control' => 'no-store']);
        }
        if ($request->path === '/_ramonak/matomo.js') {
            return new Response(200, (string) file_get_contents(__DIR__ . '/Stats/matomo.js'),
                ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=604800']);
        }
        if ($request->path === '/_ramonak/measured' && Matomo::of($site) !== null) {
            return new Response($request->method === 'POST' && $this->direct->measured($site, $request) ? 204 : 400, '', ['Cache-Control' => 'no-store']);
        }
        if ($request->path === '/_ramonak/click') {
            // a click a page tells of (clicks.js): kept at once where the site tells its visits itself, else answered and
            // forgotten, as the access log keeps the request for Stats\Collect
            parse_str($request->query, $click);
            $known = $request->method === 'POST' && is_string($click['n'] ?? null) && preg_match(Stats::CLICK, $click['n']);
            if ($known && Direct::declared($site) && is_string($click['p'] ?? null)) {
                $this->direct->click($site, $request, $click['n'], $click['p']);
            }
            return new Response($known ? 204 : 400, '', ['Cache-Control' => 'no-store']);
        }
        if (str_starts_with($request->path, '/_ramonak/form/')) {
            $salt = (string) $this->config->get('forms_salt', hash('sha256', (string) $this->config->require('var_dir') . $site->key));
            $kept = !Direct::declared($site) ? null : function (string $form, string $page) use ($site, $request): void {
                try {
                    $this->direct->lead($site, $request, $form, $page);
                } catch (\Throwable $e) {
                    error_log('ramonak: a message was kept, but not counted: ' . $e->getMessage());
                }
            };
            return (new Forms($this->db, $this->queue, $salt, $kept))->handle($site, $request, substr($request->path, strlen('/_ramonak/form/')));
        }
        if ($request->path === '/_ramonak/mcp' && Index::declared($site) !== null) {
            // the site's search as a tool for agents (Model Context Protocol)
            return (new Mcp($this->search))->handle($request, $site);
        }
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return new Response(405, '', ['Allow' => 'GET, HEAD']);
        }
        if (($resource = (new PublicResources($this->db, $this->config))->serve($site, $request->path)) !== null) {
            return $resource;
        }
        if ($request->path === '/robots.txt') {
            return Response::text((new Sitemap($this->db, $this->config->experimental()))->robots($site));
        }
        if (in_array($request->path, Icons::PATHS, true)
            && ($icon = (new Icons((string) $this->config->require('var_dir')))->serve($site, $request->path)) !== null) {
            // the site's icons, made from the one SVG its site.json names: browsers and crawlers ask for /favicon.ico unbidden
            return $icon;
        }
        if (str_starts_with($request->path, Social::PREFIX)) {
            return $this->social()->serve($request->path) ?? Response::text('No such image', 404);
        }
        if ($request->path === '/opensearch.xml' && Index::declared($site) !== null) {
            return Response::text($this->openSearch($site), 200, 'application/opensearchdescription+xml');
        }
        $indexNowKey = ((array) $this->config->get('indexnow', []))[$site->key] ?? null;
        if (is_string($indexNowKey) && $request->path === '/' . $indexNowKey . '.txt') {
            return Response::text($indexNowKey);
        }
        if (($feedLang = Feed::languageAt($site, $request->path)) !== null) {
            return Response::text((new Feed($this->db, $this->config->experimental()))->xml($site, $feedLang), 200, 'application/rss+xml');
        }
        if ($request->path === '/sitemap.xml') {
            return Response::text((new Sitemap($this->db, $this->config->experimental()))->xml($site), 200, 'application/xml');
        }
        try {
            $path = Routes::normalize($request->path);
        } catch (OperationError) {
            return $this->notFound($site, $site->defaultLanguage);
        }
        $route = $this->routes->resolve($site, $path);
        if ($route === null && $path !== mb_strtolower($path) && $this->routes->resolve($site, mb_strtolower($path)) !== null) {
            // an address typed or linked in capitals leads to its one form
            return Response::redirect($site->url(mb_strtolower($path)) . ($request->query !== '' ? '?' . $request->query : ''));
        }
        if ($route === null && $path === '/' && $site->prefixedOnly()) {
            // the root of a site whose languages all have prefixes chooses one for the visitor: their browser's, else the
            // default (x-default); never built as a file, as it differs by visitor
            // with its query: the tags of a campaign (utm_*) reach the page the statistics count
            $to = $site->home($site->negotiate($request->header('accept-language'), $this->routes->homes($site)));
            return new Response(302, '', ['Location' => $site->url($to) . ($request->query !== '' ? '?' . $request->query : ''),
                'Vary' => 'Accept-Language', 'Cache-Control' => 'private, no-store']);
        }
        if ($route === null && ($lang = Index::languageAt($site, $path)) !== null) {
            if ($path !== $request->path) {
                return Response::redirect($site->url($path) . ($request->query !== '' ? '?' . $request->query : ''));
            }
            return $this->searchPage($site, $lang, $request->query, $request->client);
        }
        if ($route === null && ($old = $this->routes->oldSuffix($site, $path)) !== null) {
            // an old address under a prefix or glued to another, as the engine before made them: where the old one leads
            if ((int) $old['status'] === 410) {
                $gone = $this->notFound($site, $site->language($path));
                $gone->status = 410;
                return $gone;
            }
            $route = $old;
        }
        if ($route === null) {
            return $this->notFound($site, $site->language($path));
        }
        $status = (int) $route['status'];
        if ($status === 301 || $status === 302) {
            // a redirect is followed at once, also from another form of its address (/old/ as /old): one hop, not two
            // with the query of the request, unless the target has its own: the tags of a campaign reach the page counted
            $target = (string) $route['target'];
            $location = str_starts_with($target, '/') ? $site->url($target) : $target;
            return Response::redirect($location . ($request->query !== '' && !str_contains($location, '?') ? '?' . $request->query : ''), $status);
        }
        if ($path !== $request->path) {
            // one form of every address: /a/ and /a//b lead to /a and /a/b
            return Response::redirect($site->url($path) . ($request->query !== '' ? '?' . $request->query : ''));
        }
        if ($status === 410) {
            $notFound = $this->notFound($site, (string) $route['lang']);
            $notFound->status = 410;
            return $notFound;
        }
        if ($this->publication->current((int) $route['item_id'], (string) $route['lang']) === null) {
            return $this->notFound($site, (string) $route['lang']);
        }
        // the generation of the built pages before rendering: a page whose sources change meanwhile is not built (PageCache)
        $since = $this->cache->generation();
        try {
            $page = $this->renderer()->page($site, $route, self::requestQuery($request->query));
        } catch (NotFound) {
            return $this->notFound($site, (string) $route['lang']);
        }
        if ($request->method === 'GET' && $request->query === '' && $request->host === $site->primaryDomain() && ($site->declaration['build'] ?? true)) {
            $this->cache->store($site->id, $request->host, $path, $page['html'], $page['deps'], $since);
        }
        return Response::html($page['html']);
    }

    /**
     * The results of the site's search for ?q= (and &page=), in the site's own template. Never built as a file and closed
     * to search engines: anyone can make a results page say anything, which a search engine must not take for the site's.
     */
    private function searchPage(Site $site, string $lang, string $queryString, string $client = ''): Response
    {
        parse_str($queryString, $values);
        $q = is_string($values['q'] ?? null) ? (string) $values['q'] : '';
        $page = is_string($values['page'] ?? null) && preg_match('/^[1-9][0-9]{0,4}$/D', $values['page']) ? (int) $values['page'] : 1;
        $found = $this->search->search($site, $lang, $q, $page, (int) (Index::declared($site)['per_page'] ?? 10), $client);
        if ($found['total'] === 0 && $found['query'] !== '') {
            $this->stats->searchedInVain($site, $q);
        }
        $response = Response::html($this->renderer()->searchPage($site, $lang, self::requestQuery($queryString), $found));
        $response->headers['X-Robots-Tag'] = 'noindex, follow';
        $response->headers['Cache-Control'] = 'private, no-cache';
        return $response;
    }

    /** OpenSearch: lets a browser add the site's search, in its default language. */
    private function openSearch(Site $site): string
    {
        $e = fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $lang = $site->defaultLanguage;
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/">'
            . '<ShortName>' . $e(mb_substr($site->name($lang), 0, 16)) . '</ShortName>'
            . '<Description>' . $e($site->name($lang)) . '</Description>'
            . '<InputEncoding>UTF-8</InputEncoding><Language>' . $e($lang) . '</Language>'
            . '<Url type="text/html" method="get" template="' . $e($site->url((string) Index::path($site, $lang))) . '?q={searchTerms}"/>'
            . '</OpenSearchDescription>' . "\n";
    }

    /** The query string of a page: its values as text, for the template (request.query.<name>). */
    private static function requestQuery(string $query): array
    {
        parse_str($query, $values);
        return array_filter($values, fn ($v) => is_string($v) && mb_strlen($v) <= 200);
    }

    private function notFound(Site $site, string $lang): Response
    {
        return Response::html($this->renderer()->notFound($site, $lang), 404);
    }
}
