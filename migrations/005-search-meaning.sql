-- The search by meaning (Search\Meaning): each document of the search in passages with the embeddings of a model (1024
-- numbers, as bge-m3 gives), filled in jobs:run; embedded_at says a document's passages are those of its current text.
-- The embeddings of queries asked are kept, and the limits on asking the model are counted. MariaDB commits each statement
-- by itself, so every one can run again after a failed run, and the column comes last.
CREATE TABLE IF NOT EXISTS search_chunk (
  id {{ID}},
  doc_id {{REF}} NOT NULL,
  site_id {{REF}} NOT NULL,
  lang VARCHAR(16) NOT NULL,
  text {{TEXT}} NOT NULL,
  embedding {{VECTOR 1024}} NOT NULL
) {{TABLE}};
CREATE INDEX IF NOT EXISTS search_chunk_doc ON search_chunk (doc_id);
CREATE INDEX IF NOT EXISTS search_chunk_site ON search_chunk (site_id, lang);
{{VECTOR_INDEX search_chunk_embedding ON search_chunk (embedding)}};
CREATE TABLE IF NOT EXISTS search_query (
  hash VARCHAR(64) NOT NULL PRIMARY KEY,
  embedding {{VECTOR 1024}} NOT NULL,
  used_at BIGINT NOT NULL
) {{TABLE}};
CREATE TABLE IF NOT EXISTS search_quota (
  quota_key VARCHAR(80) NOT NULL PRIMARY KEY,
  n INTEGER NOT NULL,
  until_at BIGINT NOT NULL
) {{TABLE}};
ALTER TABLE search_doc ADD COLUMN embedded_at BIGINT NULL;
