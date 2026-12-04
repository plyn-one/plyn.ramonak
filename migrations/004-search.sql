-- The search of a site (site.json search): one document per published item in a language, with its words reduced to their
-- stems, kept in step with publications by Search\Index::sync (every jobs:run). An item is not referenced by a foreign key:
-- a deleted item leaves its document to the next sync, which removes it.
CREATE TABLE search_doc (
  id {{ID}},
  site_id {{REF}} NOT NULL REFERENCES site(id),
  item_id {{REF}} NOT NULL,
  lang VARCHAR(16) NOT NULL,
  publication_id {{REF}} NOT NULL,
  path {{KEY}} NOT NULL,
  kind VARCHAR(64) NOT NULL,
  title {{TEXT}} NOT NULL,
  body {{TEXT}} NOT NULL,
  title_terms {{TEXT}} NOT NULL,
  terms {{TEXT}} NOT NULL,
  indexed_at BIGINT NOT NULL,
  UNIQUE (item_id, lang)
) {{TABLE}};
CREATE INDEX search_doc_site ON search_doc (site_id, lang);
{{FULLTEXT search_title ON search_doc (title_terms)}};
{{FULLTEXT search_terms ON search_doc (terms)}};
