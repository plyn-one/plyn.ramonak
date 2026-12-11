# Moving a site without losing its addresses

For a site that moves to another engine or host, whatever the engine: the steps that do not depend on Ramonak are written
so that an owner on any engine can follow them; what Ramonak does for them is said where it does.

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
