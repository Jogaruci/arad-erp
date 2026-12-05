DROP TABLE IF EXISTS files, currencies, user_preferences, settings CASCADE;
DROP VIEW IF EXISTS user_effective_permissions;
DROP TABLE IF EXISTS user_permission_overrides, user_role, role_permission, roles, permissions, modules CASCADE;
DROP TRIGGER IF EXISTS users_audit ON users;
DROP TRIGGER IF EXISTS users_protect_super_admin ON users;
DROP INDEX IF EXISTS users_email_ci_unique;
ALTER TABLE users
    DROP CONSTRAINT IF EXISTS users_uuid_unique,
    DROP COLUMN IF EXISTS uuid,
    DROP COLUMN IF EXISTS is_active,
    DROP COLUMN IF EXISTS is_super_admin,
    DROP COLUMN IF EXISTS last_login_at,
    DROP COLUMN IF EXISTS deleted_at,
    DROP COLUMN IF EXISTS version;
DROP TABLE IF EXISTS audit_log CASCADE;
DROP FUNCTION IF EXISTS erp_protect_system_role(), erp_protect_super_admin(), erp_audit(),
    erp_forbid_change(), erp_bump_version(), erp_current_ip(), erp_current_user_id();
