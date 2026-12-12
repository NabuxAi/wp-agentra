// ============================================================
// Hub MCP tokens DDL, on its own — same reason as the other
// *.schema.js files: the DDL string depends on nothing.
// ============================================================

export const SCHEMA = `
  -- Personal tokens for the hub's own MCP endpoint (/v1/mcp): one URL an
  -- AI client connects to, acting on every site its owner can reach.
  -- Only SHA-256 of the token is stored; the token itself is shown once.
  CREATE TABLE IF NOT EXISTS mcp_tokens (
    id           TEXT PRIMARY KEY,
    user_id      TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name         TEXT NOT NULL DEFAULT '',
    token_hash   TEXT NOT NULL,
    created_at   BIGINT NOT NULL,
    last_used_at BIGINT,
    revoked_at   BIGINT
  );

  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS edit_site_id TEXT REFERENCES sites(id) ON DELETE CASCADE;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS edit_paths JSONB NOT NULL DEFAULT '[]'::jsonb;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS edit_window_site_id TEXT REFERENCES sites(id) ON DELETE SET NULL;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS edit_window_paths JSONB NOT NULL DEFAULT '[]'::jsonb;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS edit_window_expires_at BIGINT;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS edit_window_post_drafts BOOLEAN NOT NULL DEFAULT FALSE;

  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS oauth_client_id TEXT;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS oauth_resource TEXT;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS oauth_expires_at BIGINT;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS oauth_refresh_hash TEXT;
  ALTER TABLE mcp_tokens ADD COLUMN IF NOT EXISTS oauth_refresh_expires_at BIGINT;
  CREATE UNIQUE INDEX IF NOT EXISTS idx_mcp_oauth_refresh_hash ON mcp_tokens(oauth_refresh_hash) WHERE oauth_refresh_hash IS NOT NULL;

  CREATE TABLE IF NOT EXISTS mcp_oauth_clients (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    redirect_uris JSONB NOT NULL,
    auth_method TEXT NOT NULL,
    secret_hash TEXT,
    created_at BIGINT NOT NULL
  );
  CREATE TABLE IF NOT EXISTS mcp_oauth_requests (
    id TEXT PRIMARY KEY,
    client_id TEXT NOT NULL REFERENCES mcp_oauth_clients(id) ON DELETE CASCADE,
    redirect_uri TEXT NOT NULL,
    resource TEXT NOT NULL,
    challenge TEXT NOT NULL,
    state TEXT,
    expires_at BIGINT NOT NULL,
    user_id TEXT REFERENCES users(id) ON DELETE CASCADE,
    session_id TEXT REFERENCES sessions(id) ON DELETE CASCADE,
    code_hash TEXT,
    decided_at BIGINT
  );
  ALTER TABLE mcp_oauth_requests ADD COLUMN IF NOT EXISTS session_id TEXT REFERENCES sessions(id) ON DELETE CASCADE;
  CREATE UNIQUE INDEX IF NOT EXISTS idx_mcp_oauth_code_hash ON mcp_oauth_requests(code_hash) WHERE code_hash IS NOT NULL;
  CREATE INDEX IF NOT EXISTS idx_mcp_oauth_request_expiry ON mcp_oauth_requests(expires_at);

  CREATE UNIQUE INDEX IF NOT EXISTS idx_mcp_tokens_hash ON mcp_tokens(token_hash);
  CREATE INDEX IF NOT EXISTS idx_mcp_tokens_user ON mcp_tokens(user_id, created_at DESC);
`
