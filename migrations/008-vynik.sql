-- vynik: the statistics' own pages at vynik.<a site's domain>, entered with a pass from the owner's Klučnik. A session is
-- kept by the hash of its token (the browser keeps the token) until Klučnik revokes it, by telling the site (vynik.revoke)
-- or by no longer allowing its member when the site asks again (checked_at).
CREATE TABLE vynik_session (
  id {{ID}},
  site_id {{REF}} NOT NULL REFERENCES site(id),
  token CHAR(64) NOT NULL,
  member VARCHAR(191) NOT NULL,
  name VARCHAR(191) NOT NULL DEFAULT '',
  created_at BIGINT NOT NULL,
  seen_at BIGINT NOT NULL,
  checked_at BIGINT NOT NULL,
  revoked_at BIGINT NULL
) {{TABLE}};
CREATE UNIQUE INDEX vynik_session_token ON vynik_session (token);
CREATE INDEX vynik_session_member ON vynik_session (site_id, member);
