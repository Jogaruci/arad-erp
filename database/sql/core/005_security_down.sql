DROP TABLE IF EXISTS user_trusted_devices, user_login_codes;
ALTER TABLE roles DROP COLUMN IF EXISTS two_factor;
ALTER TABLE users DROP COLUMN IF EXISTS backup_email, DROP COLUMN IF EXISTS must_change_password, DROP COLUMN IF EXISTS two_factor;
