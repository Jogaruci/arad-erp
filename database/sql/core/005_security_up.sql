-- Account security: backup e-mail (password reset), forced password change, two-step login with an e-mail code.
ALTER TABLE users
    ADD COLUMN backup_email         text,
    ADD COLUMN must_change_password boolean NOT NULL DEFAULT false,
    ADD COLUMN two_factor           text    NOT NULL DEFAULT 'default' CHECK (two_factor IN ('default', 'on', 'off'));
ALTER TABLE roles ADD COLUMN two_factor boolean NOT NULL DEFAULT false;

-- one-time login codes (only the hash is kept)
CREATE TABLE user_login_codes (
    id         bigserial PRIMARY KEY,
    user_id    bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    code_hash  text        NOT NULL,
    expires_at timestamptz NOT NULL,
    attempts   integer     NOT NULL DEFAULT 0,
    used_at    timestamptz,
    ip         inet,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX user_login_codes_user_idx ON user_login_codes (user_id, created_at);

-- browsers where the code was entered ("do not ask again for N days")
CREATE TABLE user_trusted_devices (
    id           bigserial PRIMARY KEY,
    user_id      bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    token_hash   text        NOT NULL UNIQUE,
    expires_at   timestamptz NOT NULL,
    user_agent   text,
    ip           inet,
    created_at   timestamptz NOT NULL DEFAULT now(),
    last_used_at timestamptz
);
