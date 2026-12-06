-- Statistics: the visits of a site made from the web server's access log (Stats\Collect), with no script and no cookie
-- on its pages. A visit keeps no address: its client is a keyed hash of the cut address and the browser, to join its
-- requests. Visits and their requests are kept for stats keep_days; what they add up to per day (stat_day) for good.
CREATE TABLE stat_visit (
  id {{ID}},
  site_id {{REF}} NOT NULL REFERENCES site(id),
  client CHAR(64) NOT NULL,
  started_at BIGINT NOT NULL,
  ended_at BIGINT NOT NULL,
  day CHAR(10) NOT NULL,
  lang VARCHAR(16) NOT NULL DEFAULT '',
  pages INT NOT NULL DEFAULT 0,
  leads INT NOT NULL DEFAULT 0,
  entry_page {{KEY}} NOT NULL DEFAULT '',
  last_page {{KEY}} NOT NULL DEFAULT '',
  source VARCHAR(16) NOT NULL DEFAULT 'direct',
  source_name VARCHAR(100) NOT NULL DEFAULT '',
  referrer {{KEY}} NOT NULL DEFAULT '',
  campaign VARCHAR(191) NOT NULL DEFAULT '',
  country CHAR(2) NOT NULL DEFAULT '',
  device VARCHAR(16) NOT NULL DEFAULT '',
  os VARCHAR(32) NOT NULL DEFAULT '',
  browser VARCHAR(32) NOT NULL DEFAULT ''
) {{TABLE}};
CREATE INDEX stat_visit_client ON stat_visit (site_id, client, ended_at);
CREATE INDEX stat_visit_day ON stat_visit (site_id, day);
CREATE INDEX stat_visit_started ON stat_visit (site_id, started_at);
-- A request of a visit: a page, a search of the site (its words, masked), or a form sent (lead; held while the engine
-- doubts it, and a lead once released).
CREATE TABLE stat_hit (
  id {{ID}},
  visit_id {{REF}} NOT NULL,
  at BIGINT NOT NULL,
  kind VARCHAR(8) NOT NULL CHECK (kind IN ('page', 'search', 'lead', 'held')),
  path {{KEY}} NOT NULL,
  detail VARCHAR(191) NOT NULL DEFAULT '',
  entry_id {{REF}} NULL
) {{TABLE}};
CREATE INDEX stat_hit_visit ON stat_hit (visit_id, at);
CREATE INDEX stat_hit_entry ON stat_hit (entry_id);
-- What the visits of a day add up to, in total (dimension '') and by page, source, country, device and the rest.
CREATE TABLE stat_day (
  site_id {{REF}} NOT NULL,
  day CHAR(10) NOT NULL,
  dimension VARCHAR(16) NOT NULL,
  value VARCHAR(191) NOT NULL,
  visits INT NOT NULL,
  pages INT NOT NULL,
  leads INT NOT NULL,
  bounces INT NOT NULL,
  seconds BIGINT NOT NULL,
  PRIMARY KEY (site_id, day, dimension, value)
) {{TABLE}};
-- Days whose visits changed since their sums were made.
CREATE TABLE stat_dirty (
  site_id {{REF}} NOT NULL,
  day CHAR(10) NOT NULL,
  PRIMARY KEY (site_id, day)
) {{TABLE}};
-- How far each access log has been read: its file's inode and the position after the last line taken.
CREATE TABLE stat_reader (
  log {{KEY}} NOT NULL PRIMARY KEY,
  inode BIGINT NOT NULL,
  position BIGINT NOT NULL,
  updated_at BIGINT NOT NULL
) {{TABLE}};
