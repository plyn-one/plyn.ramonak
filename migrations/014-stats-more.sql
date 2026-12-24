-- What the statistics tell besides visits (Stats\Collect): site searches that found nothing, clicks on what a site counts,
-- pages read by the robots of AI services, and how fast pages were answered, with the answers that were errors.
-- 1 where a search of the site (kind search) found nothing
ALTER TABLE stat_hit ADD COLUMN vain SMALLINT NOT NULL DEFAULT 0;
-- visits with a lead and clicks counted, beside the sums of a day (a day summed before takes at most one lead a visit)
ALTER TABLE stat_day ADD COLUMN converted INT NOT NULL DEFAULT 0;
ALTER TABLE stat_day ADD COLUMN clicks INT NOT NULL DEFAULT 0;
UPDATE stat_day SET converted = CASE WHEN leads > visits THEN visits ELSE leads END;
-- the searches that found nothing lately, as the engine answered them: the log tells whether a person asked
CREATE TABLE stat_nothing (
  site_id {{REF}} NOT NULL,
  phrase {{KEY}} NOT NULL,
  at BIGINT NOT NULL,
  PRIMARY KEY (site_id, phrase)
) {{TABLE}};
CREATE TABLE stat_click (
  id {{ID}},
  visit_id {{REF}} NOT NULL,
  at BIGINT NOT NULL,
  name VARCHAR(80) NOT NULL,
  path {{KEY}} NOT NULL
) {{TABLE}};
CREATE INDEX stat_click_visit ON stat_click (visit_id, at);
CREATE TABLE stat_robot (
  site_id {{REF}} NOT NULL,
  day CHAR(10) NOT NULL,
  robot VARCHAR(40) NOT NULL,
  path {{KEY}} NOT NULL,
  times INT NOT NULL,
  PRIMARY KEY (site_id, day, robot, path)
) {{TABLE}};
-- timed: requests whose time the log tells, in milliseconds; slow: those of a second or longer; errors: answers of 500 and above
CREATE TABLE stat_health (
  site_id {{REF}} NOT NULL,
  day CHAR(10) NOT NULL,
  path {{KEY}} NOT NULL,
  timed INT NOT NULL DEFAULT 0,
  ms BIGINT NOT NULL DEFAULT 0,
  max_ms BIGINT NOT NULL DEFAULT 0,
  slow INT NOT NULL DEFAULT 0,
  errors INT NOT NULL DEFAULT 0,
  error_at BIGINT NOT NULL DEFAULT 0,
  error_status INT NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, day, path)
) {{TABLE}};
