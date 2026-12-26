-- whether Matomo counted the visit, where the site is measured by one too (site.json matomo): NULL not asked, 0 not yet,
-- 1 its own script did, 2 the site told it of the visit itself (Stats\Matomo)
ALTER TABLE stat_visit ADD COLUMN matomo SMALLINT NULL;
CREATE INDEX stat_visit_matomo ON stat_visit (site_id, matomo, ended_at);
