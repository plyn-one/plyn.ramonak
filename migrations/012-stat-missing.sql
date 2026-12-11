-- Page addresses of a site that answered 404 to a search robot or to someone who followed a link to them: what a move or
-- a change lost, counted from the access log (Stats\Collect) and listed by seo.audit while they still answer nothing.
CREATE TABLE stat_missing (
  site_id {{REF}} NOT NULL,
  path {{KEY}} NOT NULL,
  robots INT NOT NULL DEFAULT 0,
  linked INT NOT NULL DEFAULT 0,
  first_at BIGINT NOT NULL,
  last_at BIGINT NOT NULL,
  referrer VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (site_id, path)
) {{TABLE}};
