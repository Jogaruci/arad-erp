-- =====================================================================
-- ARAD ERP - Core schema
-- Runs as the schema owner role (DB_OWNER_USERNAME), never as the app role.
-- {{app_role}} is replaced with the application DB role before execution.
-- =====================================================================

CREATE EXTENSION IF NOT EXISTS ltree;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;

-- ---------------------------------------------------------------------
-- Request context helpers
-- The application sets these per request:
--   SELECT set_config('erp.user_id', '<id>', false), set_config('erp.ip', '<ip>', false);
-- ---------------------------------------------------------------------
CREATE OR REPLACE FUNCTION erp_current_user_id() RETURNS bigint
LANGUAGE sql STABLE AS $$
    SELECT NULLIF(current_setting('erp.user_id', true), '')::bigint
$$;

CREATE OR REPLACE FUNCTION erp_current_ip() RETURNS inet
LANGUAGE plpgsql STABLE AS $$
BEGIN
    RETURN NULLIF(current_setting('erp.ip', true), '')::inet;
EXCEPTION WHEN others THEN
    RETURN NULL;
END;
$$;

-- Optimistic locking: every UPDATE bumps "version" and "updated_at".
-- The application updates with "... WHERE id = ? AND version = ?".
CREATE OR REPLACE FUNCTION erp_bump_version() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    NEW.version    := OLD.version + 1;
    NEW.updated_at := now();
    RETURN NEW;
END;
$$;

-- Append-only guard for ledger-like tables.
CREATE OR REPLACE FUNCTION erp_forbid_change() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Table % is append-only (% not allowed)', TG_TABLE_NAME, TG_OP
        USING ERRCODE = 'insufficient_privilege';
END;
$$;

-- ---------------------------------------------------------------------
-- Audit log (written only by triggers, SECURITY DEFINER)
-- ---------------------------------------------------------------------
CREATE TABLE audit_log (
    id          bigserial PRIMARY KEY,
    occurred_at timestamptz NOT NULL DEFAULT now(),
    user_id     bigint,
    ip          inet,
    table_name  text        NOT NULL,
    record_id   bigint,
    action      char(1)     NOT NULL CHECK (action IN ('I', 'U', 'D')),
    old_data    jsonb,
    new_data    jsonb
);
CREATE INDEX audit_log_record_idx ON audit_log (table_name, record_id, occurred_at DESC);
CREATE INDEX audit_log_user_idx   ON audit_log (user_id, occurred_at DESC);

CREATE TRIGGER audit_log_append_only
    BEFORE UPDATE OR DELETE ON audit_log
    FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();

-- Generic audit trigger. For UPDATE only the changed columns are stored.
-- Columns listed in TG_ARGV are never stored (e.g. password).
CREATE OR REPLACE FUNCTION erp_audit() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_old  jsonb;
    v_new  jsonb;
    v_key  text;
    v_skip text[] := COALESCE(TG_ARGV::text[], ARRAY[]::text[]) || ARRAY['updated_at', 'version'];
    v_id   bigint;
BEGIN
    IF TG_OP IN ('UPDATE', 'DELETE') THEN v_old := to_jsonb(OLD); END IF;
    IF TG_OP IN ('UPDATE', 'INSERT') THEN v_new := to_jsonb(NEW); END IF;

    FOREACH v_key IN ARRAY v_skip LOOP
        v_old := v_old - v_key;
        v_new := v_new - v_key;
    END LOOP;

    IF TG_OP = 'UPDATE' THEN
        -- keep only changed keys
        SELECT jsonb_object_agg(o.key, o.value), jsonb_object_agg(o.key, v_new -> o.key)
          INTO v_old, v_new
          FROM jsonb_each(v_old) o
         WHERE o.value IS DISTINCT FROM v_new -> o.key;
        IF v_old IS NULL THEN
            RETURN NEW; -- nothing relevant changed
        END IF;
    END IF;

    -- record_id: own id, otherwise the parent item / user / role of a link table
    v_id := COALESCE(
        (to_jsonb(NEW) ->> 'id')::bigint,      (to_jsonb(OLD) ->> 'id')::bigint,
        (to_jsonb(NEW) ->> 'item_id')::bigint, (to_jsonb(OLD) ->> 'item_id')::bigint,
        (to_jsonb(NEW) ->> 'user_id')::bigint, (to_jsonb(OLD) ->> 'user_id')::bigint,
        (to_jsonb(NEW) ->> 'role_id')::bigint, (to_jsonb(OLD) ->> 'role_id')::bigint);

    INSERT INTO audit_log (user_id, ip, table_name, record_id, action, old_data, new_data)
    VALUES (erp_current_user_id(), erp_current_ip(), TG_TABLE_NAME, v_id, left(TG_OP, 1), v_old, v_new);

    RETURN COALESCE(NEW, OLD);
END;
$$;

-- ---------------------------------------------------------------------
-- Users (table created by Laravel; extended here)
-- ---------------------------------------------------------------------
ALTER TABLE users
    ADD COLUMN uuid           uuid        NOT NULL DEFAULT gen_random_uuid(),
    ADD COLUMN is_active      boolean     NOT NULL DEFAULT true,
    ADD COLUMN is_super_admin boolean     NOT NULL DEFAULT false,
    ADD COLUMN last_login_at  timestamptz,
    ADD COLUMN deleted_at     timestamptz,
    ADD COLUMN version        integer     NOT NULL DEFAULT 1;
ALTER TABLE users ADD CONSTRAINT users_uuid_unique UNIQUE (uuid);
CREATE UNIQUE INDEX users_email_ci_unique ON users (lower(email));

-- The last active Super Admin can never be deleted, deactivated or demoted.
CREATE OR REPLACE FUNCTION erp_protect_super_admin() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.is_super_admin AND OLD.is_active AND OLD.deleted_at IS NULL AND (
           TG_OP = 'DELETE'
        OR NOT NEW.is_super_admin
        OR NOT NEW.is_active
        OR NEW.deleted_at IS NOT NULL
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM users
             WHERE is_super_admin AND is_active AND deleted_at IS NULL AND id <> OLD.id
        ) THEN
            RAISE EXCEPTION 'The last active Super Admin cannot be removed or deactivated'
                USING ERRCODE = 'check_violation';
        END IF;
    END IF;
    RETURN COALESCE(NEW, OLD);
END;
$$;

CREATE TRIGGER users_protect_super_admin
    BEFORE UPDATE OR DELETE ON users
    FOR EACH ROW EXECUTE FUNCTION erp_protect_super_admin();

CREATE TRIGGER users_audit
    AFTER INSERT OR UPDATE OR DELETE ON users
    FOR EACH ROW EXECUTE FUNCTION erp_audit('password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes');

-- Users do not use the version trigger on every update because Laravel
-- touches remember_token / last_login_at on login; version is bumped by the app.

-- ---------------------------------------------------------------------
-- Modules registry
-- ---------------------------------------------------------------------
CREATE TABLE modules (
    code              text        PRIMARY KEY CHECK (code ~ '^[a-z][a-z0-9_]*$'),
    name              text        NOT NULL,
    is_enabled        boolean     NOT NULL DEFAULT true,
    sort              integer     NOT NULL DEFAULT 0,
    installed_version text,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Roles & permissions
-- Permission code format: module.resource.action (e.g. purchasing.price.view)
-- ---------------------------------------------------------------------
CREATE TABLE permissions (
    id          bigserial PRIMARY KEY,
    code        text    NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
    module_code text    NOT NULL REFERENCES modules (code) ON UPDATE CASCADE,
    description text    NOT NULL DEFAULT '',
    is_sensitive boolean NOT NULL DEFAULT false,  -- e.g. delete, prices: highlighted in the UI
    is_obsolete boolean NOT NULL DEFAULT false,   -- removed from a manifest, kept for history
    created_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE roles (
    id          bigserial PRIMARY KEY,
    code        text        NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9_]*$'),
    name        text        NOT NULL,
    description text        NOT NULL DEFAULT '',
    is_system   boolean     NOT NULL DEFAULT false, -- system roles cannot be deleted
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1
);
CREATE TRIGGER roles_version BEFORE UPDATE ON roles FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER roles_audit AFTER INSERT OR UPDATE OR DELETE ON roles FOR EACH ROW EXECUTE FUNCTION erp_audit();

CREATE OR REPLACE FUNCTION erp_protect_system_role() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.is_system THEN
        RAISE EXCEPTION 'System role % cannot be deleted', OLD.code USING ERRCODE = 'check_violation';
    END IF;
    RETURN OLD;
END;
$$;
CREATE TRIGGER roles_protect_system BEFORE DELETE ON roles FOR EACH ROW EXECUTE FUNCTION erp_protect_system_role();

CREATE TABLE role_permission (
    role_id       bigint NOT NULL REFERENCES roles (id) ON DELETE CASCADE,
    permission_id bigint NOT NULL REFERENCES permissions (id) ON DELETE CASCADE,
    PRIMARY KEY (role_id, permission_id)
);

CREATE TABLE user_role (
    user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    role_id bigint NOT NULL REFERENCES roles (id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, role_id)
);
CREATE INDEX user_role_role_idx ON user_role (role_id);

-- Per-user exceptions: 'grant' adds a permission, 'deny' always wins.
CREATE TABLE user_permission_overrides (
    user_id       bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    permission_id bigint NOT NULL REFERENCES permissions (id) ON DELETE CASCADE,
    effect        text   NOT NULL CHECK (effect IN ('grant', 'deny')),
    PRIMARY KEY (user_id, permission_id)
);

CREATE TRIGGER role_permission_audit AFTER INSERT OR DELETE ON role_permission FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER user_role_audit AFTER INSERT OR DELETE ON user_role FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER user_permission_overrides_audit AFTER INSERT OR UPDATE OR DELETE ON user_permission_overrides FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- Effective permissions of a user (Super Admin is handled in the app).
CREATE VIEW user_effective_permissions AS
SELECT u.id AS user_id, p.code
  FROM users u
  JOIN user_role ur        ON ur.user_id = u.id
  JOIN role_permission rp  ON rp.role_id = ur.role_id
  JOIN permissions p       ON p.id = rp.permission_id AND NOT p.is_obsolete
 WHERE u.is_active AND u.deleted_at IS NULL
UNION
SELECT o.user_id, p.code
  FROM user_permission_overrides o
  JOIN users u       ON u.id = o.user_id AND u.is_active AND u.deleted_at IS NULL
  JOIN permissions p ON p.id = o.permission_id AND NOT p.is_obsolete
 WHERE o.effect = 'grant'
EXCEPT
SELECT o.user_id, p.code
  FROM user_permission_overrides o
  JOIN permissions p ON p.id = o.permission_id
 WHERE o.effect = 'deny';

-- ---------------------------------------------------------------------
-- Settings (per module) and user preferences (filters, columns, ...)
-- ---------------------------------------------------------------------
CREATE TABLE settings (
    id          bigserial PRIMARY KEY,
    module_code text        NOT NULL REFERENCES modules (code) ON UPDATE CASCADE,
    key         text        NOT NULL CHECK (key ~ '^[a-z][a-z0-9_.]*$'),
    value       jsonb       NOT NULL,
    updated_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1,
    UNIQUE (module_code, key)
);
CREATE TRIGGER settings_version BEFORE UPDATE ON settings FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER settings_audit AFTER INSERT OR UPDATE OR DELETE ON settings FOR EACH ROW EXECUTE FUNCTION erp_audit();

CREATE TABLE user_preferences (
    user_id    bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    key        text        NOT NULL CHECK (key ~ '^[a-z][a-z0-9_.]*$'),
    value      jsonb       NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, key)
);

-- ---------------------------------------------------------------------
-- Currencies
-- ---------------------------------------------------------------------
CREATE TABLE currencies (
    code      char(3)  PRIMARY KEY CHECK (code ~ '^[A-Z]{3}$'),
    name      text     NOT NULL,
    symbol    text     NOT NULL,
    decimals  smallint NOT NULL DEFAULT 2 CHECK (decimals BETWEEN 0 AND 6),
    is_active boolean  NOT NULL DEFAULT true,
    sort      integer  NOT NULL DEFAULT 0
);

-- ---------------------------------------------------------------------
-- Files (images, datasheets). Stored outside the public web root.
-- ---------------------------------------------------------------------
CREATE TABLE files (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    disk          text        NOT NULL DEFAULT 'local',
    path          text        NOT NULL,
    original_name text        NOT NULL,
    mime_type     text        NOT NULL,
    size_bytes    bigint      NOT NULL CHECK (size_bytes >= 0),
    sha256        char(64)    NOT NULL,
    width         integer     CHECK (width  > 0),
    height        integer     CHECK (height > 0),
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    UNIQUE (disk, path)
);
CREATE INDEX files_sha256_idx ON files (sha256);

-- ---------------------------------------------------------------------
-- Privileges for the application role
-- (default privileges grant DML on new tables; tighten here)
-- ---------------------------------------------------------------------
REVOKE ALL ON audit_log FROM {{app_role}};
GRANT SELECT ON audit_log TO {{app_role}};
REVOKE UPDATE, DELETE, TRUNCATE ON modules, permissions FROM {{app_role}};
GRANT UPDATE (is_enabled, sort, installed_version, updated_at, name) ON modules TO {{app_role}};
GRANT UPDATE (description, is_sensitive, is_obsolete, module_code) ON permissions TO {{app_role}};
REVOKE TRUNCATE ON ALL TABLES IN SCHEMA public FROM {{app_role}};
