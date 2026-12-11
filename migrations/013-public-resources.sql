-- Exact original bytes of explicitly adopted public resources, deduplicated within each site.
CREATE TABLE public_resource_blob (
  site_id {{REF}} NOT NULL REFERENCES site(id),
  sha256 CHAR(64) NOT NULL,
  bytes BIGINT NOT NULL,
  payload {{JSON}} NOT NULL,
  PRIMARY KEY (site_id, sha256)
) {{TABLE}};

CREATE TABLE public_resource (
  site_id {{REF}} NOT NULL REFERENCES site(id),
  path {{KEY}} NOT NULL,
  sha256 CHAR(64) NOT NULL,
  mode VARCHAR(16) NOT NULL CHECK (mode IN ('active', 'compat')),
  archived_at BIGINT NOT NULL,
  detached_at BIGINT NULL,
  expires_at BIGINT NULL,
  PRIMARY KEY (site_id, path),
  FOREIGN KEY (site_id, sha256) REFERENCES public_resource_blob(site_id, sha256)
) {{TABLE}};
