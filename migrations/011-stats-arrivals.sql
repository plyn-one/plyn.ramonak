-- Acquisition signals of each external page arrival.
ALTER TABLE stat_hit ADD COLUMN acquisition {{JSON}} NULL;
