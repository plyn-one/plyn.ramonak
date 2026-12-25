# Moving a site without losing its addresses

For a site that moves to another engine or host, whatever the engine: the steps that do not depend on Ramonak are written
so that an owner on any engine can follow them; what Ramonak does for them is said where it does. An installation of Ramonak that only changes its host: the last section.

An address is lost when a search engine, a link on another site or a feed reader still asks for it and the new site
answers 404. Search engines then drop the page and what other sites gave it, and a reader of a link finds nothing. A list
of the addresses that brought visitors is not enough: the move of michalevic.org (December 2026) kept every address with
search traffic and still lost the old engine's copy of every page under `/en/`, its glued relative links, its old list
pages and its news feed.

## 1. Every old address, from every source

Gather before the old site is switched off, and keep the list with the site's migration notes:

- the old site's sitemaps and feeds, and a crawl of the old site that follows every link, glued ones included;
- the old engine's database: every item with every address it answered at, in every language prefix the engine served
  (an engine with languages may serve the same text under each prefix), list and category pages with their `?page=`;
- Google Search Console for 16 months: Performance by page (the API gives it), and the export of the Pages report for
  every reason, indexed and not (the interface only; it lists addresses with no traffic);
- Yandex Webmaster: pages in search and excluded pages; Bing Webmaster where the site is there;
- the old host's access log for as long as it is kept: every address answered 200 or 304 to a search robot or to a visit
  that came by a link (Referer);
- addresses other sites link to, where a backlink source is at hand.

## 2. A map, and a decision for each

Every old address gets one of: the new page that answers the same question (301, one hop, no chain); the nearest list or
section when the page is gone but its subject stays; 410 when nothing on the new site answers it on purpose. A feed gets
a feed. An address of an even older site found in the logs is decided the same way, not left to 404.

Patterns of the old engine (a language prefix over the same text, relative links glued to the page they stood on, a
trailing slash) are written down as patterns. Ramonak follows the first two by itself for any address whose last
segments are a redirected old address (docs/architecture.md, section 7) and the slash always; another engine needs them
as rules of its own.

In Ramonak the map goes in with `redirect.import` (at most 5000 at once; a redirect never hides a page).

## 3. The check before the switch and after it

Before: every address of the list asked of the new site, on a test address or with the host's name forced, answers 200,
or one 301 to an address that answers 200, or 410 where decided. After the switch: the same list again on the real
address, and the sitemap of the new site submitted.

## 4. The weeks after

- Daily for two weeks, then weekly: the addresses that answered 404 to a search robot or to a link. Ramonak lists them in
  `seo.audit` (`missing_addresses`) where the installation reads its access log; on another engine read the access log or
  the 404 report of the search engines. Each one found gets its decision from step 2.
- Search Console's Pages report and URL inspection of the main pages after the first week: new pages indexed, old ones
  moving to "Page with redirect". The report lags several days behind the site.

## An installation of Ramonak to another host

A move of the whole installation, by commands of the engine; it changes no address. The old one is only read, so it can be
taken back until its host is given up.

1. **The new installation, empty.** `releases/<first 12 of the commit>/` with the commit the old one runs, its `vendor/`
   (`composer install --no-dev`) and `RELEASE` with the full commit; `current` linked to it; `shared/config.php` of its own;
   `var/` and the document root's `index.php`, which names the configuration. Then `migrate` and `htaccess`, and nothing
   else: `site:sync` would make the database no longer empty. Run the commands of this move and the tasks with `umask 022`:
   where the web server is another user, folders of built pages closed to it are passed over in silence and every page is
   made anew.
2. **The configuration is written, not copied.** Of the new host: `database`, the folders (`var_dir`, `sites_dir`,
   `cache_dir`, `media_dir`, `public_dir`), `stats.log` and its `own` addresses, `host_folders`, the paths of `backup`. The
   same as before: `bridge`, `indexnow`, `mail`, `csp`, `security_headers` and the rest, their secrets carried privately,
   never in the package. Set `forms_salt` on both where it is not set: left out, it is made from the path of `var/`. The
   import names the entries still missing (`config_missing`).
3. **Before.** On the old host: `move:answers <site> > before.json` for each site.
4. **The package.** Stop the old host's cron, so that no letter is sent from both, and let nothing be published until the
   end. `move:export <task> --public=assets` (every folder and file of the document root that is the sites' own) makes it in
   a private workspace. It holds personal data: carry it over SSH only (`rsync -a`), and `storage:finish <workspace>` after.
5. **The import.** On the new host: `move:import <package>`. It goes only into an empty database and empty folders, holds
   each file and table to its digest, and makes the search anew. Left behind on purpose: built pages, how far the access log
   was read, nonces, and the meaning of the search, which `search:embed` makes again.
6. **After.** `move:answers <site> > after.json` on the new host, `move:compare before.json after.json`: nothing may differ.
   Then the same addresses through the web server, with the host's name forced (`curl --resolve`), and a built page twice.
7. **The switch.** The domain and its certificate on the new host, the cron there (`jobs:run`, `backup:due`), then DNS, its
   TTL lowered a day before. A form sent and its letter received, `release:status`, a backup and its restore.
8. **Back.** Before anything was written on the new host: DNS back and the old cron on. After that, the same move the other
   way, into an empty installation on the old host: the import never writes over one that holds a site.

A database may change its kind on the way (SQLite, MariaDB). The answers of the search then differ, as each ranks
in its own way: read those by eye, everything else must be equal. PHP and its image libraries may differ: pictures move as they
are, only smaller copies are made anew, and the icons of a site drawn from its SVG answer 404 where the host has no Imagick
with SVG: compare `host:check` of both hosts first (docs/hosting.md).

Tried between two hosts on 25 December 2026 with made-up content: Linux with PHP 8.5 to FreeBSD with PHP 8.3 and back, 243
addresses, SQLite on both. Only the five icons differed, for that reason. The same day a real site, 461 addresses, MariaDB
to SQLite, PHP 8.4 to 8.3: only the three answers of the search differed.
