-- Phone app for Check in / Check out (/attend): connected phones (long-lived token per phone) and one-time pairing codes (QR in My HR).
CREATE TABLE hr_app_devices (
    id           bigserial PRIMARY KEY,
    uuid         uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    employee_id  bigint      NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    user_id      bigint      REFERENCES users (id) ON DELETE CASCADE,
    name         text        NOT NULL DEFAULT 'Phone',
    token_hash   text        NOT NULL UNIQUE,
    created_at   timestamptz NOT NULL DEFAULT now(),
    last_used_at timestamptz,
    last_ip      inet,
    revoked_at   timestamptz
);
CREATE INDEX hr_app_devices_emp_idx ON hr_app_devices (employee_id) WHERE revoked_at IS NULL;

CREATE TABLE hr_app_pair_codes (
    id          bigserial PRIMARY KEY,
    employee_id bigint      NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    code_hash   text        NOT NULL UNIQUE,
    expires_at  timestamptz NOT NULL,
    used_at     timestamptz,
    created_at  timestamptz NOT NULL DEFAULT now()
);
