-- Forms: an entry the engine doubts (no Origin, no ticket of when its page opened, sent sooner than a person could write
-- it, links of advertising) is kept with the reasons and not mailed, until someone releases it (form.release).
ALTER TABLE form_entry ADD COLUMN held VARCHAR(255) NULL;
