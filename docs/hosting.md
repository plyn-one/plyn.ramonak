# The hostings tried, and what none of them says of itself

What a server gives the engine it answers itself: `php bin/ramonak host:check` in the unpacked engine, before an
installation too. Another version of PHP on the command line is asked by its own path, as
`/opt/alt/php83/usr/bin/php bin/ramonak host:check`; the PHP of the web is asked as told below. Here stands only what no
command on the server tells, each with where it was read and when. The installations of an owner are described in the
owner's own place.

## The PHP of the web

It may have another version, other extensions and limits than the command line, and on some hostings it runs on another
machine. It is asked by a file of a name nobody guesses in the document root, opened once in the browser or by curl and
deleted at once, as its answer tells strangers about the server:

```sh
f=check-$(openssl rand -hex 16).php   # in the document root; /home/me/ramonak/current is the unpacked engine
cat > "$f" <<'PHP'
<?php
foreach (['Host', 'Process', 'Config'] as $class) {
    require '/home/me/ramonak/current/src/' . $class . '.php';
}
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(Ramonak\Host::look(__DIR__), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
PHP
curl -s "https://<the domain>/$f"; rm "$f"
```

Compare `php`, `extensions`, `avif` and `lacks` with the answer of the command line. The programs and `crontab` matter
only there, as releases, tasks and backups run from it. No answer, or an error 500, most often means `open_basedir`: the
PHP of the web may not read the folder of the engine.

## Uberspace

- From 6 EUR a month, one sum for all spaces of an owner, no term: a space runs while its account is topped up.
  [Product](https://uberspace.de/en/product/), 25 December 2026.
- The access log is off until `uberspace web log enable caddy-access`; it is kept seven days, and disabling deletes it.
  [Manual](https://u8manual.uberspace.de/web_logs/), 25 December 2026.
- Snapshots of the files and dumps of the databases, daily and weekly, for seven weeks, read under `/backup`; not `~/logs`
  nor folders named `tmp`, `cache`, `.cache` or `no_backup`. [Manual](https://u8manual.uberspace.de/basics_backup/),
  25 December 2026.
- Every domain of a space shares one document root (`host_folders` of the configuration parts them).

## Hostinger

- Tasks are set in its panel (Websites, Manage, Cron Jobs), in UTC; one saved is not edited but made anew.
  [Help](https://www.hostinger.com/support/1583465-how-to-set-up-a-cron-job-at-hostinger/), 25 December 2026.
- The access log is seen and downloaded only in the panel (Analytics, Access logs), up to seven days back, so the
  statistics of the engine have nothing to read: a site there counts its visits itself (`"visits": true` in site.json).
  [Help](https://www.hostinger.com/support/how-long-hostinger-keeps-website-access-logs/), 25 December 2026.
- SSH from the plan Premium up.
  [Help](https://www.hostinger.com/support/1583245-how-to-connect-to-a-hosting-plan-via-ssh-in-hostinger/), 25 December 2026.
- A `favicon.ico` that is no file of the document root is answered 404, though with the icon the engine draws: save that
  answer there as a file once. Tried 25 December 2026.
- After 20 new connections to MariaDB in one second, of all sites of the account together, every further one is refused
  ("Operation not permitted") until a second is quiet; `~/.logs/mysql_connection_limit.log` tells of it. An application
  that asks much at once, as the first page of Matomo does, must space its requests. SQLite knows no such limit. Tried 26
  December 2026.
- A certificate asked for before DNS leads there fails and waits for a retry, for up to hours, during which a site with
  HSTS does not open. After the switch of DNS, `install_certificate` of Klucnik's tool `hostinger` asks anew, answered in
  half a minute. Tried 26 December 2026.
- What an owner pays and until when: the tool `hostinger` of the owner's Klucnik.

## alwaysdata

- Free for personal needs, without a term: 1 GB, 256 MB of memory, three days of backups. For anything else from 5 EUR a
  month without tax, 50 GB. [Prices](https://www.alwaysdata.com/en/pricing/), 25 December 2026.
- Tasks are set in its panel (Advanced, Scheduled tasks) or by its API, each minute at most.
  [Help](https://help.alwaysdata.com/en/docs/web-hosting/tasks/), 25 December 2026.
- The access log names no language of the browser until the panel gives it a format of one's own (Web, Sites, the site,
  Logs, Custom) with `{request_header:accept-language}` in quotes at the end.
  [Help](https://help.alwaysdata.com/en/docs/web-hosting/sites/customizing/formatting-http-logs/), 25 December 2026; tried
  24 December 2026.
- SSH and the web are two machines on one disk. `stats.log` is written as a full path: HOME ends with a slash in tasks and
  not over SSH, and the log would be read twice. Tried 24 December 2026.
- A database is made in the panel, and its users connect encrypted (`database.ssl_ca`). Tried 24 December 2026.
- The free plan runs two PHP processes, ended after 185 seconds without a request. Tried 24 December 2026.

## MyDevil

- The smallest plan, MD1: 200 zl a year, 110 for half a year or 20 a month, with tax, often at a discount; 25 GB, SSH.
  [Prices](https://www.mydevil.net/nasza-oferta/), 25 December 2026.
- A trial of MD1 lasts 14 days, for 1 zl. Tried 24 December 2026.
- SSH lets in some addresses of Cloudflare and not others, so Klučnik, which comes from a new one each time, is refused now
  and then (`ssh_connect_failed`): `reach` of the tool `hosting` goes through another target. Tried 25 December 2026.
- Tasks by `crontab` or the panel. [Help](https://pomoc.mydevil.net/Cron/), 25 December 2026.
- The access log lies in `~/domains/<domain>/logs/access/`, up to 90 days.
  [Help](https://pomoc.mydevil.net/Logi/), 25 December 2026. It names neither the host (`stats.host`) nor the language of the
  browser nor how long an answer took. Tried 24 December 2026.
- The PHP of the web reads only the folder of its site until `open_basedir` in the panel names the installation too
  ([help](https://pomoc.mydevil.net/PHP/), 25 December 2026), and has no HOME. Tried 24 December 2026.
- The web server sends the built pages itself, without the headers of `.htaccess`: no `X-Content-Type-Options`, frame or
  referrer policy, and no `X-Robots-Tag` on an experimental installation. Tried 24 December 2026.
