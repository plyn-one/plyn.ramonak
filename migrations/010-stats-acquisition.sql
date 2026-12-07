-- Original acquisition signals, kept for the lifetime of the visit.
ALTER TABLE stat_visit ADD COLUMN acquisition {{JSON}} NULL;
