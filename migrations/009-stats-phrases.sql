-- Statistics: the phrases a search engine showed the site for, per day, as the engine reports them (Google Search Console,
-- Yandex Webmaster; the frame's Klučnik brings them, stats.phrases_put), with the page shown where the engine names it.
CREATE TABLE stat_phrase (
  site_id {{REF}} NOT NULL,
  day CHAR(10) NOT NULL,
  engine VARCHAR(16) NOT NULL,
  phrase VARCHAR(191) NOT NULL,
  page {{KEY}} NOT NULL DEFAULT '',
  impressions INT NOT NULL,
  clicks INT NOT NULL,
  position DOUBLE NOT NULL,
  PRIMARY KEY (site_id, day, engine, phrase, page)
) {{TABLE}};
-- The tags of the ad a visit came from: its channel, keyword and ad (utm_medium, utm_term, utm_content).
ALTER TABLE stat_visit ADD COLUMN medium VARCHAR(100) NOT NULL DEFAULT '';
ALTER TABLE stat_visit ADD COLUMN term VARCHAR(191) NOT NULL DEFAULT '';
ALTER TABLE stat_visit ADD COLUMN content VARCHAR(191) NOT NULL DEFAULT '';
