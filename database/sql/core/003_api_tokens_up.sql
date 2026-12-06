-- =====================================================================
-- API tokens for other systems (e.g. Aster Data). Only the SHA-256 hash is stored;
-- the token itself is shown once when it is created.
-- =====================================================================
CREATE TABLE api_tokens (
    id           bigserial PRIMARY KEY,
    name         text        NOT NULL,                        -- e.g. "Aster Data"
    token_hash   char(64)    NOT NULL UNIQUE,
    token_hint   text        NOT NULL,                        -- last 4 characters, to recognise it
    abilities    text[]      NOT NULL DEFAULT '{}',           -- e.g. {serials.write}
    user_id      bigint      NOT NULL REFERENCES users (id),  -- the user the system acts as (audit log)
    last_used_at timestamptz,
    last_used_ip inet,
    revoked_at   timestamptz,
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at   timestamptz NOT NULL DEFAULT now()
);
CREATE TRIGGER api_tokens_audit AFTER INSERT OR DELETE ON api_tokens FOR EACH ROW EXECUTE FUNCTION erp_audit('token_hash');
