# Ramonak: architecture

Ramonak is a web engine for sites that agents build and keep. A one-page site takes only the kernel and the modules it needs;
a large application adds modules without rewriting the kernel. This document fixes the decisions of the first slice, which
serves the new michalevic.org, and the seams that let the engine grow past it. What changes here is decided in the journal
of this place (kept in Klucnik) first.

## 1. What is inside and what is not

Inside: the kernel, the modules, their contracts, the data model, the operations, rendering and the SEO contract, the
queue, releases. Outside, and never in this repository:

- a site's kinds of content, templates, theme and settings: in its owner's repository (for Legal Status,
  `Legal-Status-UAB/sites/<site>/`);
- a site's content: in its database on its hosting;
- keys and roles: in the Klucnik of the owner's frame;
- page layout: `plyn-one/plyn.prastora`, linked by each site.

## Site composition with Prastora (target contract)

The shared target contract for the layout/core, opt-in UI modules, optional Ramonak adapter and site-owned design is maintained in [Prastora's site-contract.md](https://github.com/plyn-one/plyn.prastora/blob/main/docs/site-contract.md). Ramonak's opt-in template adapter is documented in [prastora.md](prastora.md) (Plyn Laba #1124). This architecture remains the authority for Ramonak's existing publishing, language routing, content, form handling and SEO implementation. The Prastora contract does not change runtime behavior before the associated adapter/tests (#1139) and checker/modules (#1129/#1134) are implemented. An individual site pins compatible releases and keeps its templates and CSS in its own owner's frame.

## 2. Runtime

- PHP 8.2 or later, no framework. Composer for a few libraries, each chosen for one job: Twig for templates, a router,
  a TOML reader. The whole runtime is a release archive with its `vendor/`; the host needs no Composer.
- MariaDB 10.6+ (11.4 on the first host) in production; SQLite for tests and local work. Every query goes through the
  data layer (section 4), so both run the same code; SQL that only one of them speaks lives in one adapter.
  Where the server asks for an encrypted connection, `database.ssl_ca` in `shared/config.php` names the file of
  certificate authorities (such as /etc/ssl/certs/ca-certificates.crt); the backup's dump uses it too.
  Such a connection may take tens of milliseconds to open (36-80 on alwaysdata): `database.persistent` keeps it open
  between requests, one for each PHP process.
- Twig because agents know it well, it escapes by default, and a sandbox can confine a template edited from content.
  Templates are compiled and cached per release.
- No JavaScript is required to read a page. A module may add a script for an interaction, never for content.

## 3. Kernel and modules

The kernel does five things: it reads the configuration of the installation and its sites, composes the active modules,
resolves a request to a site, a language and a route, runs one operation or one rendering, and records what happened.
Everything else is a module.

A module declares itself in `module.php`, returning a plain array:

| key | what it declares |
|---|---|
| `name`, `version`, `requires` | identity and the modules (with versions) it needs |
| `tables` | migrations it owns, under its own prefix |
| `operations` | the operations it provides (section 5) |
| `routes` | URL patterns it serves, each exclusive or a fallback |
| `templates` | its Twig namespace |
| `jobs` | kinds of background job it handles |
| `extends` | extension points of other modules it contributes to, with an order |
| `provides` | extension points it opens to others, with how contributions combine |

The registry composes the declarations at start (cached per release) and refuses to start when two modules claim one
exclusive route, table prefix, operation or job kind, or when a requirement is missing. No module overrides another
silently, and none reaches into another's tables: it calls the other's operations or uses an extension point.

Modules of the first slice: `core` (sites, languages, routing, rendering, SEO), `content`, `publication`, `translation`,
`redirects`, `media`, `forms`, `jobs`, `bridge` (operations over HTTP for Klucnik), `release`.

## 4. Data

A site's content is in its database. The model is relational and indexed for the reads a page makes; flexible fields of a
kind live in one JSON column of a version, checked against the kind's schema when written.

| table | holds |
|---|---|
| `site` | a site of the installation: key, default language, settings |
| `site_domain` | its domains: primary, alias (301 to primary), staging |
| `site_language` | its languages: tag, path prefix (may be empty), order, whether machine translation is on |
| `item` | one thing of the site independent of language: kind, parent, position, state |
| `item_version` | an item in one language at one revision: fields, origin (`source`, `edited`, `machine`), the source version it was made from, author, time |
| `publication` | which version of an item in a language is public: who published (agent or person), when, which publication it replaced |
| `review` | what a person said of a publication: `ok_for_now` or `needs_work`, a note, who and when |
| `route` | a path of a site in a language: to an item, or a redirect (301, 302, 410) to a path or URL |
| `media`, `media_text` | files with checksum and type; alt text and caption per language |
| `form_entry` | enquiries, with the page and language they came from |
| `job` | the queue: kind, payload, state, attempts, run after, lock |
| `event` | every operation that changed something: actor, operation, subject, before and after references |

Rules held by construction, not by reminders:

- A version is never changed after it is written; an edit is a new version.
- What is public is only what a `publication` row points to; rendering reads publications, never drafts. Rollback is a new
  publication of an earlier version.
- A machine version is written only by the translation job; an `edited` version of the same item and language makes later
  machine versions stop for it. When the source gets a newer version, an edited translation is marked stale, not replaced.
- A route's path is unique per site; changing an item's path keeps the old path as a 301 to the new one.

The kinds of content of a site (their fields, which are translatable, their template), its domains and languages are
declared in the site's directory, `site.json`, which `bin/ramonak site:sync <site>` writes into the database and the
engine keeps compiled as PHP for OPcache. A new kind needs no migration.

## 5. Operations

An operation is a PHP class with a name (`content.save`), an input schema, the permission it needs and one method. The same
operations serve agents, a later administration interface and an API; none of them has logic of its own.

First slice: `site.status`, `content.list`, `content.read`, `content.save` (a new version of the fields given; with
`merge: true`, of those over the latest version in that language), `publication.publish`,
`publication.rollback`, `review.add`, `route.set`, `redirect.set`, `redirect.import`, `redirect.delete`, `content.delete`, `media.add`, `translation.request`,
`form.list`, `form.delete`, `form.release`, `form.discard`, `cache.purge`, `job.list`, `stats.summary`, `stats.breakdown`,
`stats.visits`, `stats.robots`, `stats.health`.

Forms: a site declares its forms in `site.json` under `forms` (fields with type, limit and label per language, the
addresses to notify, a trap field for robots). A form posts to `/_ramonak/form/<name>` from the site's own pages; the entry
is checked, kept in `form_entry` and mailed by the job `form.notify` through the mail of the installation (`mail` in
`shared/config.php`: the host's sendmail or a mail server), and the visitor returns to the page with `#<name>-sent` or
`#<name>-error`, so built pages stay the same for everyone. A form's `keep_days` bounds how long its entries are kept: `jobs:run`
deletes older ones.
A robot is told it succeeded in any case. One that fills the trap leaves nothing; one that does not is held: its entry is
kept with the reasons (`held`) and not mailed when the request names no Origin, brings no ticket of when its page opened
(the engine's `/_ramonak/forms.js`, added to every page with such a form, asks `?ticket` as the page opens), comes sooner
than three seconds after it, or carries links of advertising. Held entries are read with `form.list` `held` and mailed,
when a person finds them real, with `form.release`; those found to be spam are removed with `form.discard`, which
touches held entries only.

Statistics: `jobs:run` reads the web server's access log on from where it stopped (config `stats`: `log`, `geoip`,
`timezone`, `keep_days`, `assets`, `own`, `host`) and makes visits of it, with no script and no cookie on the pages
(`src/Stats`). The log is JSON lines of Caddy or the common format with the host first (or without it: `host` says whose log it is) and, best, Accept-Language in
quotes at the end; `log` with a `*` is a log of a new file each day (alwaysdata: `admin/logs/http/*/http-*.log`). A page counts when it was sent whole to a browser that says its language or loads the site's own styles,
and does not name itself a robot; requests of one browser at one address with less than half an hour between them are
one visit, which keeps a keyed hash of them, never the address. A form sent is a lead of its visit once the site kept it
and holds no doubt of it: `form.release` makes a held one a lead on the day it was sent. Visits and their requests
(`stat_visit`, `stat_hit`) are kept `keep_days`; their sums per day by page, source, country, device and the rest
(`stat_day`) for good. `stats.summary`, `stats.breakdown` and `stats.visits` read them. The phrases people searched the
site by come from the search engines themselves: the frame's Klucnik brings them every day from Google Search Console
and Yandex Webmaster (`stats.phrases_put`, the days it brings replacing those kept, `stat_phrase`), and `stats.phrases`
reads them by phrase or by page. A visit from an ad keeps its tags: campaign, medium, term (its keyword) and content.

Every sum of a day also keeps the visits with a lead (`lead_rate`, so each source, country or page tells how often it brings
one). A search of the site that found nothing is noted as it is answered (`stat_nothing`, two days) and told once the log
shows a person asked it: the dimension `search_empty`. Of all requests, robots' too, `stats.robots` tells which pages the
robots of AI services read (`stat_robot`), and `stats.health` the slowest pages, where the log tells how long an answer took
(Caddy's `duration`, or the seconds after the agent in the common format), and the answers of 500 and above (`stat_health`).

Clicks are counted only where a site asks: `"clicks": true` in site.json for its links to a phone, mail or messenger
(`phone`, `email`, `sms`, `telegram`, `whatsapp`, `viber`, `signal`, `messenger`) and its forms (`form-start:<form>`,
`form-send:<form>`), and `data-click="<name>"` on any element of a template or a page, without that setting too: the name
is of a-z, 0-9, `-`, `_` and `:`, and with it a link counts under that name instead of its own. Such pages get
`/_ramonak/clicks.js`, which asks `/_ramonak/click?n=<name>&p=<page>` and keeps nothing in the browser; the engine answers
204 and writes nothing, as the access log keeps the request, and the collector joins it to the visit (`stat_click`,
dimensions `click` and `click_page`). A visit with a click is not a bounce.

A site can count its visits itself instead, whatever the log of its hosting holds, or without one: `"visits": true` in
site.json. Its pages get `/_ramonak/seen.js`, which tells the site that a page was opened, and on arrival from
elsewhere the address the visitor came from without its query, the `utm_*` tags and that an ad was clicked (`POST
/_ramonak/seen`); the engine keeps it at once (`src/Stats/Direct.php`) in the same tables, so every report stays the
same. Clicks and searches of such a site are kept the same way, and its log then tells only how it answered: robots of
AI, speed, errors, 404s. Of the visitor the country, device, system and browser are kept; not the address, the agent or
the click numbers of ads. Pages are of one visit by the network of the address (the first half of an IPv4, as phones
and VPNs change the rest) and the browser; the key of that join is random and new each day (`var/visit-key`), and the
joining hash is removed when its day is over, so one person on two days is two visitors. A form sent marks its visit as
ended with a message, with no link to it and without its exact moment; one held as doubtful is not counted, and
released it is mailed, not counted. A browser that runs no script is not counted.

A Matomo of the owner can count such a site beside the engine, to compare the two: `"matomo": {"url":
"https://stats.example.org", "site": 3, "dimension": 1}` in site.json. The last script of each page
(`/_ramonak/matomo.js`) asks for Matomo's own only once the page has loaded and the browser is idle, sets no cookie, and
tells the site when Matomo has answered that the page is counted; the policy of the pages lets in exactly that script and
its address. Of a visit Matomo did not count, since a browser blocks it or the page was left too soon, the engine tells it
half an hour after its end (`src/Stats/Matomo.php`): the pages, their time, a form sent, the country and where it came
from, not the address or the browser. The visit dimension marks it `told by the site`, so that a comparison can leave it
out. This needs a token of Matomo that may write (config `matomo`, by site key); without one only the script counts. The
privacy settings of Matomo (the address cut, days kept) are its own.

vynik: the same statistics as pages for people at `vynik.<domain of a site>` (`src/Vynik`, `templates/vynik`), drawn on
the server with no script. A person enters with a pass from the owner's Klucnik (config `vynik`: `klucnik`, or `sites.<site
key>`), which lets them in and knows who may see which site: base64url JSON `{v, site, host, member, name, state, exp}` and
its HMAC with the site's bridge key, alive two minutes and taken once (`Vynik\Pass`). The session that follows has no end
of its own: it ends when the person leaves, when Klucnik calls `vynik.revoke`, or when the site, asking Klucnik every few
hours (`POST <klucnik>/git/vynik/check`), no longer finds the member allowed. `vynik.sessions` lists who is in;
`bin/ramonak vynik:pass` gives the installation's administrator a pass of their own.

Every operation that changes something writes an `event` in the same transaction.

## 6. Agents and people: through Klucnik

Agents do not log in to a site. The Klucnik of the owner's frame gets a tool `site`; the site and Klucnik share a bridge
key (in the installation's `shared/config.php` and in Klucnik's secrets). Klucnik signs each request to
`POST /_ramonak/api` (HMAC over method, host, path, time, a nonce, the actor and the body; `src/Bridge/Bridge.php`) and
adds who is acting (member id, level, agent); the site refuses a request older than five minutes or a nonce it has seen,
and maps the level to its permissions:

| level in Klucnik | may |
|---|---|
| administrator | everything, releases included |
| trusted | content, publication, rollback, routes, redirects, media, reviews |
| staff | read, save drafts, add reviews |

An agent checks its work and publishes; a person reviews whenever they like, through their agent or later in an
administration interface built on the same operations. No acceptance is final: a reviewed publication can be replaced
like any other.

## 7. Rendering and the SEO contract

A request is resolved: domain to site (an alias redirects to the primary domain), path prefix to language, path to route.
A site may give every language its prefix (`/ru/…`, `/en/…`); then its root `/` sends a visitor (302, `Vary:
Accept-Language`, never built as a file) to the first of their browser's languages whose home is published, each tag
looked up whole and then without its last part (`be-Latn-BY`, `be-Latn`, `be`), else to its default language, which a
search engine also gets, or the first with a home where the default has none; the home pages name the root as
`x-default`, other pages the version in the default language. A page offers the languages it is published in and those
whose home is. Old addresses without a prefix are kept as 301s to their new pages. An unknown address whose last segments
are a redirected old address (an earlier engine's copy of its pages under a language prefix, `/en/news/x` beside
`/news/x`, or its relative links glued to the page they stood on, `/news/news/x`) answers as that old address does; one
segment is taken so only after a language-like prefix or itself, and a page answers only at its own address. Moving a
site: docs/moving.md.
A route to an item renders its published version with the kind's template; a redirect answers with its code; nothing
found answers 404 with the site's page for it.

Every page, by default and without a module of its own:

- one `<main>` region with the content;
- `<title>`, meta description, canonical URL, `hreflang` alternates for each language with a publication, and
  `x-default`;
- correct status codes, HEAD, and no trailing-slash or case duplicates (one form, the other 301);
- `sitemap.xml` per site and language from publications; `robots.txt` per site;
- the site's icons from its one logo, `icon.svg` among its templates (site.json `icon` may name another file and the
  background, otherwise the logo's first fill); the same file is the pages' logo, `site.logo` (a data URI):
  `/favicon.ico` (16, 32, 48 px), `/icon.svg`, `/apple-touch-icon.png` (180 px on the background), the Android icons and
  `/manifest.webmanifest`, at the root of each host, made on first request; every page links them with their version;
- a feed (RSS 2.0) per language of the newest published items of one kind, where site.json declares `feed` (`kind`,
  `path` under the language's prefix, default `feed.xml`, `title` per language, `limit`, default 20), named in the head of
  every page of that language (Render\Feed); search engines take it as a sitemap of what is new, and an old site's feed
  address leads to it by a redirect;
- on any installation marked experimental: `X-Robots-Tag: noindex, nofollow` on every response and an empty sitemap.
  Indexing is switched on per site, by an administrator.

A published page is written on its first request as a file under `public/_cache/<host><path>/index.html`, which the
web server then sends by itself (the `.htaccess` that `bin/ramonak htaccess` writes into the public folder of a release): measured on Apache with the
example site, 0.38 ms at the median against 1.27 ms rendered by PHP. Each built page records what it was made from
(an item, or a list of a kind); a publication, a move or a rollback removes exactly those pages, and the next request
builds them again. A release starts with an empty cache. The same measurement on the hosting (A-Rozum/rudy, October 2026)
gave 0.49 ms for a file and 4 to 5 ms for a page rendered from the database, which is why built pages come first.

Structured data (JSON-LD): the organization of the site (site.json `schema.organization`, such as LegalService) on its
home pages, and the type a kind declares (`schema`: Article, NewsArticle, BlogPosting) with headline, author, dates and
publisher. The dates a reader and a search engine see are the material's own: `date`, the date it belongs to (of the
interview, of the original article, of the post it was in), and `updated`, set only when it was revised in substance and
shown as such; without it dateModified is `date`. The engine sets `updated` itself on `content.save` (when the kind has
the field): against the version published in that language, at least 4 words a reader sees added, removed or replaced
(1 in 100 of a long text, up to 20), or a picture or a video that came or went, date it today; the editor's own date and
input `updated: "keep"` win. Moving a material between sites (imports), a machine translation or fixing a typo dates
nothing. When it
reached this server is an internal record of publications, for rollback and for who did what, and only the sitemap's
lastmod, read by crawlers, follows it. A publication can be scheduled (`publication.publish` with `at`, or
`publication.schedule`): the job publish runs it within a minute of its time. Every publication, move and removal tells
the engines of IndexNow (Bing, Yandex and others) of its addresses; the site serves its key at `/<key>.txt`. One scheme
(https) and one case (lower) answer every address; the others are 301s.

robots.txt carries Yandex's Clean-param for campaign parameters and blocks no AI crawler; responses, from PHP and from
the web server alike, carry HSTS (not on an experimental installation), nosniff, SAMEORIGIN, a referrer policy and a
window of their own (Cross-Origin-Opener-Policy same-origin): `security_headers` of the configuration changes a value
or drops one with null (HSTS with includeSubDomains where every host of the domain has https); the web server
compresses text and gives versioned assets a year of cache. Open Graph and Twitter cards come with the head (its og:locale is the `locale` of the language in site.json, else its
tag), and so
does the reader's saved colour scheme (Prastora's `prastora.theme`), set before the first paint.

A Content-Security-Policy (Csp; config `csp`: off, report-only or enforce, for all sites or by site key) keeps scripts
to the site's own files and the engine's one inline script (the colour scheme, by its hash): one header for every
answer of a site, from PHP and from the web server alike, and never for a host of `host_folders`. Inline styles differ
by page (the first paint), so in enforce a page carries them in a meta right after its charset, as hashes of the styles
of its head; the head is the template's, and what a page's content holds is in its body, where no style gains trust.
A page without the meta keeps the header: scripts closed, inline styles allowed. A site names what else it uses in
`site.json` `csp` (a map's tiles, a video's frame); scripts never open to `'unsafe-inline'`, `'unsafe-eval'` or `*`. A
change of the mode or of a site's sources makes its built pages out of date, as a template's change does. Trusted Types
are on with it by default (config `trusted_types`, for all sites or by site key): no script may turn a string into
markup or code (innerHTML, document.write, eval, a script's src) and no policy may be made (`trusted-types 'none'`),
unless a site names its own in `site.json` `csp` `trusted-types`.

A page waits for no stylesheet and asks first for what it shows first. The link of its Prastora core marked
`data-prastora-inline` becomes the core's rules the page can use, and a `<style data-ramonak-subset>` of the site's own
styles becomes its rules the page can use, indexed where the page is built (Render\CssIndex, Prastora's index of
subset.mjs repeated); the whole of each is linked for print and let into the screen by Prastora's full.js, so what a
script adds later is styled too (Render\FirstPaint). The site writes its styles once, whole; it never sorts them by
page. An img with `fetchpriority="high"` (from `image(src, {fetchpriority: 'high'})` or by hand) loads at once and is
preloaded from the head with its srcset and sizes. A picture in the columns of a canvas gets the width of its block as its
sizes, from the frames the page's core declares (Media\Layout: data-x, data-xp, data-xw, nested canvases), and a lazy one
begins them with auto, so a browser that lays it out first takes the width it has; sizes written in the template stay. The operation `seo.audit` lists what a
search engine would find wrong in what is published: pages no text links to, links that lead nowhere or through a
redirect, missing, duplicate or overlong titles and descriptions, missing dates, machine translations waiting for review,
and, where the installation keeps statistics, the addresses that answered 404 in the last 30 days to a search engine's
robot or to someone who came by a link and still answer nothing (`missing_addresses`, from the access log; what
scanners try is left out).

Left out on purpose, as outdated or of no effect: the Host and Crawl-delay directives of robots.txt (Yandex reads 301s
and its Webmaster settings), Yandex's Original texts (closed), keyword density and the keywords meta tag, a canonical of
later list pages to the first (each page of a list is its own canonical), FAQ markup for rich results (ended on 7 May
2026), llms.txt and AI-specific markup.

### Search

A site that declares `search` in `site.json` (`path`, default `search`; `title` per language; `template`, default
`search.twig`; `exclude`, kinds left out; `boost`, kind => factor; `per_page`) has its own search of what a visitor can
read. `Search\Index::sync`, run by every `jobs:run` (and `bin/ramonak search:sync`), keeps one document per published
item in a language in step with publications, routes and removals, so no operation has to remember it; a site whose
declaration cannot be read is skipped. A document holds the item's title and the text of its translated text and HTML
fields, and their words reduced to stems: Russian by Snowball, English by the first step of Porter2, Belarusian by its
endings, a word of another script by its own script's rules. MariaDB ranks with full-text indexes, SQLite with FTS5; a
word of the title weighs three times one of the text, and the site weighs its kinds. A query that finds nothing in the
reader's language looks in the others and says so (`wider`).

- `/<prefix>/<path>?q=` renders the results in the site's template (`search`: query, results with `title_html` and
  `snippet` as HTML with the words marked, total, page, pages, wider). Never built as a file; `noindex, follow` in the
  head and in `X-Robots-Tag`, as anyone can make a results page say anything. Templates find the address in
  `site.search.path`.
- Every page of such a site names `/opensearch.xml`, so a browser can add the search.
- By meaning, where `shared/config.php` has `search_embeddings` (`provider` cloudflare, `account`, `key` or `key_file`,
  `model`, default `@cf/baai/bge-m3`; `limits`: `min_similarity` 0.5, `within` 0.08, `per_minute` 20 per address,
  `daily_queries` 3000): every document in passages of about 700 characters with the model's embeddings (`search:embed`,
  and `jobs:run` 40 documents a run), MariaDB's `VECTOR` with a cosine index from 11.7. The pages nearest in meaning join
  those found by words by reciprocal rank fusion; a page found only by meaning shows its nearest passage. A query's
  embedding is kept; past a limit, or when the model is slower than 3 s, the words answer alone.
- `/_ramonak/mcp` is a stateless, read-only Model Context Protocol server over Streamable HTTP with `search_site` and
  `read_page`: an agent sees what a visitor sees. Queries may go to outside services by the owner's decision of
  2026-12-04; the site sends no visitor's address or cookies with them.

## 8. Translation

When a source version is published, a `translation` job is queued for each language of the site with machine translation
on, unless that language has an edited version that follows a newer source. A machine version is public to visitors at once but closed to search engines (noindex, out of hreflang and the
sitemap) until as many distinct reviewers as the site asks (`machine_reviews`, 1 by default; 0 opens it at once) have
reviewed it as `ok_for_now` and none as `needs_work`. The job asks the model route of the frame's
Klucnik (its limit and accounting apply), writes a `machine` version and publishes it. The site's glossary of terms is kept in
its declaration by direction, `glossary.<from>.<to>`, a list of source and target pairs, since one site has sources in
several languages; for Legal Status it is generated from `Legal-Status-UAB/translation` (tools/term.py glossary).

## 9. Queue

Jobs run from cron every minute through `bin/ramonak jobs:run`, each with a lock and a time limit, retried with backoff and
left `failed` with its reason after the last attempt. Nothing slow runs while a page is being served.

## 10. Releases

A release is an archive built from a checked commit (code, `vendor/`, compiled assets). It is uploaded into
`releases/<commit>/` on the host, its migrations run, then the `current` symlink is switched in one step; the previous
release stays for rollback. Secrets and the database settings live in `shared/`, outside every release and outside the
document root. Upload and switch go through the hosting connection of the frame's Klucnik; the first installation is the
same steps done once by an administrator's agent.

Release retention can be inspected with `release:prune --dry-run` and applied with
`release:prune --apply`, under the release lock and after a health probe. Set `releases_keep` to 2 for
the running engine and its actual previous release only; `site_snapshots_keep` to 1 for one previous
set of site files (the live set is separate). Existing defaults stay 5, with site snapshots following
releases_keep unless overridden. The newest usable site rollback snapshot is protected even when a failed
deployment is newer. Unrecognized directories are not deleted.

### Storage of temporary work

Agents creating temporary files use `bin/ramonak storage:create <kind> <task> <purpose>` and write only to
the returned private `path` (data/ under var/workspaces). The task references the frame's journal; the
purpose explains why this workspace exists. `storage:finish <id>` is called only after workers no longer
need the files. Completion starts retention: work 24 hours, backup and migration 7 days.
Active work is never expired by age; old active work is flagged for review. Repeated finish does not extend
retention. No secrets belong in the metadata.

`storage:status` reports managed workspaces, logical file bytes, purpose, task and expiry, plus unclassified
entries in the old backups directory. `storage:prune --dry-run` previews eligible work; `storage:prune --apply`
removes only completed expired managed workspaces. Set `storage_auto_prune` to true in shared/config.php to
perform the same cleanup once daily through jobs:run. It is off by default. No arbitrary path is accepted for
removal and symbolic links are not followed. Old backups require classification by the owner; database revisions,
release and site rollback files, published media, secrets and disaster-recovery backups are outside this cleanup.
A workspace is temporary, not a replacement for independently verified disaster-recovery backups.

### Disaster recovery

The opt-in CLI uses Restic (installed by the owner) and the frame Klucnik's scoped B2 credential.
Configure backup in shared/config.php: restic (absolute executable, default /usr/bin/restic),
credential_file (private JSON from backblaze deliver_key), password_file (private file, at least
32 characters, independently recoverable outside the hosting account), sources (nonempty list of
explicit absolute paths), optional mariadb_dump (absolute executable). Include the site declarations,
templates, required media/assets, configuration files and auxiliary application data explicitly.
Do not include the live database, WAL, cache, workspaces, releases, credential file or password file.
A SQLite snapshot uses the online backup API and integrity_check. MariaDB uses a single-transaction
dump of InnoDB tables with credentials in a private temporary client file, never in arguments.
The manifest records the engine commit and database SHA-256; a backup with a failed command is not
reported as successful. The database staging workspace expires after one day through Storage.

Run backup:init once, then backup:run, backup:status, backup:verify (reads all repository data),
backup:restore <full-snapshot-id>. Restore always uses a new private workspace, verifies Restic's
restored files and the database checksum, and checks SQLite integrity. A MariaDB dump needs an
additional import into a distinct database; this CLI never imports into the live database. Finish
the restore workspace after inspection. Recover the recorded engine release and map the restored
absolute source paths onto the new installation; do not activate restored jobs or mail before review.

Use a separate repository per installation and a single writer. These operations share the release
lock, use --no-lock with a non-deleting B2 key, and require external serialization of any other
reader/writer or maintenance tool. Never run prune concurrently. The proposed retention is 7 daily,
4 weekly, 3 monthly snapshots, but remote deletion is not implemented; it needs separate authority
and verification. Schedule backup:run separately from jobs:run; monitor age/failure and rotate the
scoped B2 key before expiration. No automatic backup or live restore is enabled by this release.


## 11. Growing

What the first slice keeps open, so that a large application does not need another engine:

- every read and write through the data layer and operations: a cache, read replicas or another store go in behind them;
- the queue as a seam: jobs can move to a separate worker or service;
- modules as the unit of growth: search, accounts, payments, a catalogue, an API for others are modules with the same
  contracts;
- the host as configuration: nothing depends on shared hosting; a VPS or containers run the same release.

Nothing of these is built before a site needs it.

For ancillary application databases, backup.additional_databases is an optional named map of database settings (dsn/user/password/ssl_ca), with names distinct from primary. Each is snapshotted independently, not atomically across databases, stored in the same encrypted snapshot, and checked by restore. Old snapshots without ancillary entries remain readable. A MariaDB checksum is not a successful import; restore into a separate schema and verify it before relying on the backup. Set backup.schedule to true to use backup:due in a frequent, separate cron invocation. It runs at most once per 24 hours after success, retries failures after one hour, and maintains one private bounded backup-state.json (also returned by backup:status). Manual backup:run updates this same state. Backup CLI commands do not construct the live Kernel. A failed or interrupted run never advances last_success. No remote pruning is automatic. The fixed backup:maintenance --dry-run previews 7 daily, 4 weekly, 3 monthly and at least the last two snapshots, grouped by the stable host. --apply requires a separate short-lived key for the exact restic/ prefix on private stdin. Under the release lock it checks fresh successful state, validates the complete plan, protects the newest two, reads every data blob before removal, uses Restic's repository locks for forget/prune, then checks the remaining set and repository. No age-based deletion of individual packs is allowed. A controller must issue and revoke the temporary maintenance key; never put it in config or pass it as an argument.
