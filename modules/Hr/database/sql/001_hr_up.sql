-- =====================================================================
-- HR module: employees, documents, positions, groups, policies, calendar,
-- shifts, attendance, leave, salary structures, payroll, reimbursements.
-- All tables start with hr_. Nothing in other modules depends on them; they
-- use only core tables (users, files, settings, doc_sequences).
-- Sensitive numbers (PAN, Aadhaar, bank account) are stored encrypted by the
-- application (Laravel Crypt, APP_KEY) in *_enc columns.
-- =====================================================================

-- ---------------------------------------------------------------------
-- Lists (set up in HR → Settings)
-- ---------------------------------------------------------------------
CREATE TABLE hr_departments (
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL CHECK (btrim(name) <> ''),
    is_active  boolean     NOT NULL DEFAULT true,
    sort       integer     NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_departments_name_uq ON hr_departments (lower(name));

CREATE TABLE hr_positions (                     -- job titles (stanowiska)
    id            bigserial PRIMARY KEY,
    name          text        NOT NULL CHECK (btrim(name) <> ''),
    department_id bigint      REFERENCES hr_departments (id) ON DELETE SET NULL,
    description   text,
    is_active     boolean     NOT NULL DEFAULT true,
    sort          integer     NOT NULL DEFAULT 0,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_positions_name_uq ON hr_positions (lower(name));

CREATE TABLE hr_groups (                        -- employee groups (shifts, policies)
    id          bigserial PRIMARY KEY,
    name        text        NOT NULL CHECK (btrim(name) <> ''),
    description text,
    is_active   boolean     NOT NULL DEFAULT true,
    sort        integer     NOT NULL DEFAULT 0,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_groups_name_uq ON hr_groups (lower(name));

CREATE TABLE hr_experience_levels (             -- Trainee, Junior, Senior, ...
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL CHECK (btrim(name) <> ''),
    is_active  boolean     NOT NULL DEFAULT true,
    sort       integer     NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_experience_levels_name_uq ON hr_experience_levels (lower(name));

CREATE TABLE hr_employment_types (              -- Permanent, Probation, Contract, Intern, ...
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL CHECK (btrim(name) <> ''),
    is_active  boolean     NOT NULL DEFAULT true,
    sort       integer     NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_employment_types_name_uq ON hr_employment_types (lower(name));

CREATE TABLE hr_document_types (                -- Aadhaar, PAN, Offer letter, ...
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL CHECK (btrim(name) <> ''),
    is_active  boolean     NOT NULL DEFAULT true,
    sort       integer     NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_document_types_name_uq ON hr_document_types (lower(name));

CREATE TABLE hr_work_locations (                -- places where attendance may be marked (GPS)
    id         bigserial PRIMARY KEY,
    name       text          NOT NULL CHECK (btrim(name) <> ''),
    latitude   numeric(10,7),
    longitude  numeric(10,7),
    radius_m   integer       NOT NULL DEFAULT 150 CHECK (radius_m BETWEEN 10 AND 100000),
    is_active  boolean       NOT NULL DEFAULT true,
    sort       integer       NOT NULL DEFAULT 0,
    created_at timestamptz   NOT NULL DEFAULT now(),
    updated_at timestamptz   NOT NULL DEFAULT now(),
    version    integer       NOT NULL DEFAULT 1
);

-- Work shifts. weekly_off: [{"day":7}, {"day":6,"weeks":[2,4]}] (ISO day 1=Mon..7=Sun; weeks = which
-- occurrences in the month, none = every week).
CREATE TABLE hr_shifts (
    id                   bigserial PRIMARY KEY,
    name                 text        NOT NULL CHECK (btrim(name) <> ''),
    start_time           time        NOT NULL DEFAULT '09:00',
    end_time             time        NOT NULL DEFAULT '18:00',
    break_minutes        integer     NOT NULL DEFAULT 60 CHECK (break_minutes >= 0),
    early_in_minutes     integer     NOT NULL DEFAULT 120 CHECK (early_in_minutes >= 0),  -- check-in accepted from start - this
    grace_minutes        integer     NOT NULL DEFAULT 15  CHECK (grace_minutes >= 0),     -- still "present", not late
    half_day_after_min   integer     NOT NULL DEFAULT 120 CHECK (half_day_after_min >= 0), -- later than start + this = half day
    absent_after_min     integer     NOT NULL DEFAULT 240 CHECK (absent_after_min >= 0),   -- later than start + this = absent
    min_hours_full       numeric(5,2),                                                     -- optional: fewer worked hours = half day
    weekly_off           jsonb       NOT NULL DEFAULT '[{"day":7}]',
    color                text        NOT NULL DEFAULT '#57ace9',
    is_default           boolean     NOT NULL DEFAULT false,
    is_active            boolean     NOT NULL DEFAULT true,
    sort                 integer     NOT NULL DEFAULT 0,
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    version              integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_shifts_name_uq ON hr_shifts (lower(name));
CREATE UNIQUE INDEX hr_shifts_one_default ON hr_shifts (is_default) WHERE is_default;

-- ---------------------------------------------------------------------
-- Employees
-- ---------------------------------------------------------------------
CREATE SEQUENCE hr_employee_code_seq;

CREATE TABLE hr_employees (
    id                  bigserial PRIMARY KEY,
    uuid                uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    code                text        NOT NULL,
    first_name          text        NOT NULL CHECK (btrim(first_name) <> ''),
    last_name           text,
    name                text        GENERATED ALWAYS AS (btrim(first_name || ' ' || COALESCE(last_name, ''))) STORED,
    status              text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
    user_id             bigint      UNIQUE REFERENCES users (id) ON DELETE SET NULL,
    photo_file_id       bigint      REFERENCES files (id) ON DELETE SET NULL,
    department_id       bigint      REFERENCES hr_departments (id) ON DELETE SET NULL,
    position_id         bigint      REFERENCES hr_positions (id) ON DELETE SET NULL,
    group_id            bigint      REFERENCES hr_groups (id) ON DELETE SET NULL,
    experience_level_id bigint      REFERENCES hr_experience_levels (id) ON DELETE SET NULL,
    employment_type_id  bigint      REFERENCES hr_employment_types (id) ON DELETE SET NULL,
    work_location_id    bigint      REFERENCES hr_work_locations (id) ON DELETE SET NULL,
    manager_id          bigint      REFERENCES hr_employees (id) ON DELETE SET NULL,   -- reports to
    join_date           date,
    confirmation_date   date,
    exit_date           date,
    exit_reason         text,
    birth_date          date,
    gender              text        CHECK (gender IN ('male', 'female', 'other')),
    marital_status      text,
    blood_group         text,
    father_name         text,
    phone               text,
    alt_phone           text,
    email               text,                    -- work e-mail (payslips are sent here, else personal)
    personal_email      text,
    address_current     text,
    address_permanent   text,
    emergency_name      text,
    emergency_relation  text,
    emergency_phone     text,
    pan_enc             text,                    -- encrypted
    aadhaar_enc         text,                    -- encrypted
    bank_account_enc    text,                    -- encrypted
    bank_name           text,
    bank_ifsc           text,
    bank_branch         text,
    uan                 text,
    pf_number           text,
    esi_number          text,
    pf_enabled          boolean     NOT NULL DEFAULT false,
    esi_enabled         boolean     NOT NULL DEFAULT false,
    pt_enabled          boolean     NOT NULL DEFAULT true,
    attendance_required boolean     NOT NULL DEFAULT true,
    nfc_uid             text,
    notes               text,
    custom              jsonb       NOT NULL DEFAULT '{}',    -- extra fields defined in HR settings
    created_by          bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    version             integer     NOT NULL DEFAULT 1,
    CHECK (manager_id IS NULL OR manager_id <> id),
    CHECK (exit_date IS NULL OR join_date IS NULL OR exit_date >= join_date)
);
CREATE UNIQUE INDEX hr_employees_code_uq ON hr_employees (upper(code));
CREATE UNIQUE INDEX hr_employees_nfc_uq ON hr_employees (upper(nfc_uid)) WHERE nfc_uid IS NOT NULL;
CREATE INDEX hr_employees_status_idx ON hr_employees (status, name);
CREATE INDEX hr_employees_manager_idx ON hr_employees (manager_id);

-- employee code: prefix from HR settings (employee.code_prefix, default EMP) + 4 digits
CREATE OR REPLACE FUNCTION hr_assign_employee_code() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_prefix text;
    v_code   text;
BEGIN
    IF NEW.code IS NULL OR btrim(NEW.code) = '' THEN
        SELECT value #>> '{}' INTO v_prefix FROM settings WHERE module_code = 'hr' AND key = 'employee.code_prefix';
        v_prefix := COALESCE(NULLIF(btrim(v_prefix), ''), 'EMP');
        LOOP
            v_code := v_prefix || lpad(nextval('hr_employee_code_seq')::text, 4, '0');
            EXIT WHEN NOT EXISTS (SELECT 1 FROM hr_employees WHERE upper(code) = upper(v_code));
        END LOOP;
        NEW.code := v_code;
    END IF;
    NEW.code := btrim(NEW.code);
    RETURN NEW;
END;
$$;
CREATE TRIGGER hr_employees_code BEFORE INSERT ON hr_employees FOR EACH ROW EXECUTE FUNCTION hr_assign_employee_code();

-- extra approvers (leave / expenses) besides the manager
CREATE TABLE hr_employee_approvers (
    employee_id bigint NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    approver_id bigint NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    PRIMARY KEY (employee_id, approver_id),
    CHECK (employee_id <> approver_id)
);
CREATE INDEX hr_employee_approvers_approver_idx ON hr_employee_approvers (approver_id);

-- scanned documents
CREATE TABLE hr_employee_files (
    employee_id      bigint      NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    file_id          bigint      NOT NULL REFERENCES files (id) ON DELETE CASCADE,
    document_type_id bigint      REFERENCES hr_document_types (id) ON DELETE SET NULL,
    note             text,
    valid_until      date,
    sort             integer     NOT NULL DEFAULT 0,
    created_by       bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at       timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (employee_id, file_id)
);

-- shift of an employee or of a whole group for a period (employee assignment wins over group)
CREATE TABLE hr_shift_assignments (
    id          bigserial PRIMARY KEY,
    shift_id    bigint      NOT NULL REFERENCES hr_shifts (id) ON DELETE CASCADE,
    employee_id bigint      REFERENCES hr_employees (id) ON DELETE CASCADE,
    group_id    bigint      REFERENCES hr_groups (id) ON DELETE CASCADE,
    date_from   date        NOT NULL,
    date_to     date,
    note        text,
    created_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    CHECK ((employee_id IS NULL) <> (group_id IS NULL)),
    CHECK (date_to IS NULL OR date_to >= date_from)
);
CREATE INDEX hr_shift_assignments_emp_idx ON hr_shift_assignments (employee_id, date_from);
CREATE INDEX hr_shift_assignments_grp_idx ON hr_shift_assignments (group_id, date_from);

-- ---------------------------------------------------------------------
-- Calendar
-- ---------------------------------------------------------------------
CREATE TABLE hr_holidays (
    id         bigserial PRIMARY KEY,
    date       date        NOT NULL,
    name       text        NOT NULL CHECK (btrim(name) <> ''),
    kind       text        NOT NULL DEFAULT 'public' CHECK (kind IN ('public', 'company', 'optional')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1,
    UNIQUE (date, name)
);
CREATE INDEX hr_holidays_date_idx ON hr_holidays (date);

-- ---------------------------------------------------------------------
-- Leave
-- ---------------------------------------------------------------------
CREATE TABLE hr_leave_types (
    id                      bigserial PRIMARY KEY,
    code                    text         NOT NULL CHECK (code ~ '^[A-Za-z0-9_-]{1,12}$'),
    name                    text         NOT NULL CHECK (btrim(name) <> ''),
    color                   text         NOT NULL DEFAULT '#57ace9',
    is_paid                 boolean      NOT NULL DEFAULT true,
    annual_quota            numeric(6,2) NOT NULL DEFAULT 0 CHECK (annual_quota >= 0),
    accrual                 text         NOT NULL DEFAULT 'yearly' CHECK (accrual IN ('yearly', 'monthly', 'none')),
    carry_forward           boolean      NOT NULL DEFAULT false,
    carry_forward_max       numeric(6,2),
    encashable              boolean      NOT NULL DEFAULT false,
    encash_max              numeric(6,2),
    encash_basis            text         NOT NULL DEFAULT 'basic' CHECK (encash_basis IN ('basic', 'gross')),
    sandwich                boolean      NOT NULL DEFAULT false,   -- holidays / weekly offs inside the leave count as leave
    half_day                boolean      NOT NULL DEFAULT true,
    allow_negative          boolean      NOT NULL DEFAULT false,   -- may be taken without balance (e.g. LWP)
    max_days                numeric(6,2),                          -- at once
    min_notice_days         integer,
    document_after_days     numeric(6,2),                          -- document (e.g. medical) required for longer leave
    gender                  text         CHECK (gender IN ('male', 'female')),
    is_active               boolean      NOT NULL DEFAULT true,
    sort                    integer      NOT NULL DEFAULT 0,
    created_at              timestamptz  NOT NULL DEFAULT now(),
    updated_at              timestamptz  NOT NULL DEFAULT now(),
    version                 integer      NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_leave_types_code_uq ON hr_leave_types (upper(code));

CREATE OR REPLACE FUNCTION hr_assign_number() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.number IS NULL OR NEW.number = '' THEN
        NEW.number := erp_next_doc_number(TG_ARGV[0]);
    END IF;
    RETURN NEW;
END;
$$;

CREATE TABLE hr_leave_requests (
    id            bigserial PRIMARY KEY,
    uuid          uuid         NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number        text         NOT NULL UNIQUE,
    employee_id   bigint       NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    leave_type_id bigint       NOT NULL REFERENCES hr_leave_types (id),
    date_from     date         NOT NULL,
    date_to       date         NOT NULL,
    half_start    boolean      NOT NULL DEFAULT false,   -- first day only half
    half_end      boolean      NOT NULL DEFAULT false,   -- last day only half
    days          numeric(6,2) NOT NULL CHECK (days > 0),
    reason        text,
    status        text         NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected', 'cancelled')),
    file_id       bigint       REFERENCES files (id) ON DELETE SET NULL,
    decided_by    bigint       REFERENCES users (id) ON DELETE SET NULL,
    decided_at    timestamptz,
    decision_note text,
    created_by    bigint       REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz  NOT NULL DEFAULT now(),
    updated_at    timestamptz  NOT NULL DEFAULT now(),
    version       integer      NOT NULL DEFAULT 1,
    CHECK (date_to >= date_from)
);
CREATE INDEX hr_leave_requests_emp_idx ON hr_leave_requests (employee_id, date_from);
CREATE INDEX hr_leave_requests_status_idx ON hr_leave_requests (status);
CREATE TRIGGER hr_leave_requests_number BEFORE INSERT ON hr_leave_requests FOR EACH ROW EXECUTE FUNCTION hr_assign_number('LR');

-- the days of an approved request (one row per date; portion 0.5 or 1) – used by attendance and payroll
CREATE TABLE hr_leave_days (
    request_id    bigint       NOT NULL REFERENCES hr_leave_requests (id) ON DELETE CASCADE,
    employee_id   bigint       NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    leave_type_id bigint       NOT NULL REFERENCES hr_leave_types (id),
    date          date         NOT NULL,
    portion       numeric(3,2) NOT NULL CHECK (portion IN (0.5, 1)),
    PRIMARY KEY (request_id, date)
);
CREATE INDEX hr_leave_days_emp_idx ON hr_leave_days (employee_id, date);

-- leave balance ledger (credit +, debit −) per calendar year
CREATE TABLE hr_leave_ledger (
    id             bigserial PRIMARY KEY,
    employee_id    bigint       NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    leave_type_id  bigint       NOT NULL REFERENCES hr_leave_types (id),
    year           integer      NOT NULL CHECK (year BETWEEN 2000 AND 2100),
    days           numeric(7,2) NOT NULL,
    kind           text         NOT NULL CHECK (kind IN ('opening', 'accrual', 'adjustment', 'taken', 'carry_forward', 'lapse', 'encashment')),
    period         date,                                  -- accrual month / encashment payroll month
    request_id     bigint       REFERENCES hr_leave_requests (id) ON DELETE CASCADE,
    note           text,
    created_by     bigint       REFERENCES users (id) ON DELETE SET NULL,
    created_at     timestamptz  NOT NULL DEFAULT now()
);
CREATE INDEX hr_leave_ledger_emp_idx ON hr_leave_ledger (employee_id, year, leave_type_id);
CREATE UNIQUE INDEX hr_leave_ledger_accrual_uq ON hr_leave_ledger (employee_id, leave_type_id, year, period) WHERE kind = 'accrual';
CREATE TRIGGER hr_leave_ledger_append_only BEFORE UPDATE ON hr_leave_ledger FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();

-- ---------------------------------------------------------------------
-- Attendance
-- ---------------------------------------------------------------------
CREATE TABLE hr_attendance_punches (
    id          bigserial PRIMARY KEY,
    employee_id bigint        NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    at          timestamptz   NOT NULL DEFAULT now(),
    method      text          NOT NULL CHECK (method IN ('web', 'mobile', 'nfc', 'manual', 'import')),
    direction   text          NOT NULL DEFAULT 'auto' CHECK (direction IN ('in', 'out', 'auto')),
    latitude    numeric(10,7),
    longitude   numeric(10,7),
    accuracy_m  integer,
    location_id bigint        REFERENCES hr_work_locations (id) ON DELETE SET NULL,
    distance_m  integer,
    accepted    boolean       NOT NULL DEFAULT true,
    reason      text,                                   -- why not accepted / note
    device      text,
    ip          inet,
    created_by  bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX hr_attendance_punches_emp_idx ON hr_attendance_punches (employee_id, at);
CREATE TRIGGER hr_attendance_punches_append_only BEFORE UPDATE ON hr_attendance_punches FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();

-- one row per employee and day (made from the punches, or entered by HR = is_manual)
CREATE TABLE hr_attendance (
    id             bigserial PRIMARY KEY,
    employee_id    bigint      NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    date           date        NOT NULL,
    shift_id       bigint      REFERENCES hr_shifts (id) ON DELETE SET NULL,
    first_in       timestamptz,
    last_out       timestamptz,
    worked_minutes integer,
    late_minutes   integer,
    status         text        NOT NULL CHECK (status IN ('present', 'late', 'half_day', 'absent', 'on_duty', 'work_from_home')),
    is_manual      boolean     NOT NULL DEFAULT false,
    note           text,
    updated_by     bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at     timestamptz NOT NULL DEFAULT now(),
    updated_at     timestamptz NOT NULL DEFAULT now(),
    version        integer     NOT NULL DEFAULT 1,
    UNIQUE (employee_id, date)
);
CREATE INDEX hr_attendance_date_idx ON hr_attendance (date);

-- ---------------------------------------------------------------------
-- Salary: pay heads, structure of each employee (dated revisions)
-- ---------------------------------------------------------------------
CREATE TABLE hr_pay_heads (
    id           bigserial PRIMARY KEY,
    code         text          NOT NULL CHECK (code ~ '^[A-Z0-9_]{1,20}$'),
    name         text          NOT NULL CHECK (btrim(name) <> ''),
    kind         text          NOT NULL CHECK (kind IN ('earning', 'deduction', 'employer')),
    calc         text          NOT NULL CHECK (calc IN ('fixed', 'percent', 'manual', 'pf_employee', 'pf_employer', 'esi_employee', 'esi_employer', 'pt', 'reimbursement', 'encashment')),
    percent      numeric(9,4),                             -- calc = percent
    percent_of   text[]        NOT NULL DEFAULT '{}',      -- codes of the heads the percent is taken from
    prorate      boolean       NOT NULL DEFAULT true,      -- reduce for unpaid days
    pf_base      boolean       NOT NULL DEFAULT false,     -- part of the PF wage (Basic, DA)
    esi_base     boolean       NOT NULL DEFAULT true,      -- part of the ESI gross
    taxable      boolean       NOT NULL DEFAULT true,
    on_payslip   boolean       NOT NULL DEFAULT true,
    is_active    boolean       NOT NULL DEFAULT true,
    sort         integer       NOT NULL DEFAULT 0,
    created_at   timestamptz   NOT NULL DEFAULT now(),
    updated_at   timestamptz   NOT NULL DEFAULT now(),
    version      integer       NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_pay_heads_code_uq ON hr_pay_heads (code);

CREATE TABLE hr_salaries (
    id             bigserial PRIMARY KEY,
    employee_id    bigint        NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    effective_from date          NOT NULL,
    note           text,
    created_by     bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at     timestamptz   NOT NULL DEFAULT now(),
    updated_at     timestamptz   NOT NULL DEFAULT now(),
    version        integer       NOT NULL DEFAULT 1,
    UNIQUE (employee_id, effective_from)
);

CREATE TABLE hr_salary_lines (
    salary_id   bigint        NOT NULL REFERENCES hr_salaries (id) ON DELETE CASCADE,
    pay_head_id bigint        NOT NULL REFERENCES hr_pay_heads (id),
    amount      numeric(14,2),                     -- fixed: monthly amount
    percent     numeric(9,4),                      -- percent: own percent instead of the head's default
    PRIMARY KEY (salary_id, pay_head_id)
);

-- ---------------------------------------------------------------------
-- Reimbursement of expenses
-- ---------------------------------------------------------------------
CREATE TABLE hr_expense_categories (
    id               bigserial PRIMARY KEY,
    name             text          NOT NULL CHECK (btrim(name) <> ''),
    description      text,
    max_per_claim    numeric(14,2),
    monthly_limit    numeric(14,2),
    requires_receipt boolean       NOT NULL DEFAULT true,
    is_active        boolean       NOT NULL DEFAULT true,
    sort             integer       NOT NULL DEFAULT 0,
    created_at       timestamptz   NOT NULL DEFAULT now(),
    updated_at       timestamptz   NOT NULL DEFAULT now(),
    version          integer       NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_expense_categories_name_uq ON hr_expense_categories (lower(name));

CREATE TABLE hr_expense_claims (
    id              bigserial PRIMARY KEY,
    uuid            uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number          text          NOT NULL UNIQUE,
    employee_id     bigint        NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    category_id     bigint        NOT NULL REFERENCES hr_expense_categories (id),
    expense_date    date          NOT NULL,
    amount          numeric(14,2) NOT NULL CHECK (amount > 0),
    approved_amount numeric(14,2) CHECK (approved_amount >= 0),
    description     text          NOT NULL,
    status          text          NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted', 'approved', 'rejected', 'paid', 'cancelled')),
    pay_via         text          NOT NULL DEFAULT 'payroll' CHECK (pay_via IN ('payroll', 'direct')),
    payroll_month   date,                                -- first day of the month whose payroll pays it
    payslip_id      bigint,
    paid_at         timestamptz,
    paid_note       text,
    decided_by      bigint        REFERENCES users (id) ON DELETE SET NULL,
    decided_at      timestamptz,
    decision_note   text,
    created_by      bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at      timestamptz   NOT NULL DEFAULT now(),
    updated_at      timestamptz   NOT NULL DEFAULT now(),
    version         integer       NOT NULL DEFAULT 1
);
CREATE INDEX hr_expense_claims_emp_idx ON hr_expense_claims (employee_id, expense_date DESC);
CREATE INDEX hr_expense_claims_status_idx ON hr_expense_claims (status, payroll_month);
CREATE TRIGGER hr_expense_claims_number BEFORE INSERT ON hr_expense_claims FOR EACH ROW EXECUTE FUNCTION hr_assign_number('EXP');

CREATE TABLE hr_expense_files (
    claim_id bigint  NOT NULL REFERENCES hr_expense_claims (id) ON DELETE CASCADE,
    file_id  bigint  NOT NULL REFERENCES files (id) ON DELETE CASCADE,
    sort     integer NOT NULL DEFAULT 0,
    PRIMARY KEY (claim_id, file_id)
);

-- ---------------------------------------------------------------------
-- Policies (company / department / position / group)
-- ---------------------------------------------------------------------
CREATE TABLE hr_policies (
    id             bigserial PRIMARY KEY,
    uuid           uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    title          text        NOT NULL CHECK (btrim(title) <> ''),
    scope          text        NOT NULL DEFAULT 'company' CHECK (scope IN ('company', 'department', 'position', 'group')),
    department_id  bigint      REFERENCES hr_departments (id) ON DELETE CASCADE,
    position_id    bigint      REFERENCES hr_positions (id) ON DELETE CASCADE,
    group_id       bigint      REFERENCES hr_groups (id) ON DELETE CASCADE,
    body           text,
    file_id        bigint      REFERENCES files (id) ON DELETE SET NULL,
    effective_from date,
    requires_ack   boolean     NOT NULL DEFAULT false,
    is_published   boolean     NOT NULL DEFAULT false,
    created_by     bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at     timestamptz NOT NULL DEFAULT now(),
    updated_at     timestamptz NOT NULL DEFAULT now(),
    version        integer     NOT NULL DEFAULT 1,
    CHECK (
        (scope = 'company'    AND department_id IS NULL AND position_id IS NULL AND group_id IS NULL) OR
        (scope = 'department' AND department_id IS NOT NULL) OR
        (scope = 'position'   AND position_id IS NOT NULL) OR
        (scope = 'group'      AND group_id IS NOT NULL))
);

CREATE TABLE hr_policy_acks (
    policy_id       bigint      NOT NULL REFERENCES hr_policies (id) ON DELETE CASCADE,
    employee_id     bigint      NOT NULL REFERENCES hr_employees (id) ON DELETE CASCADE,
    policy_version  integer     NOT NULL,
    acknowledged_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (policy_id, employee_id)
);

-- ---------------------------------------------------------------------
-- Payroll
-- ---------------------------------------------------------------------
CREATE TABLE hr_payroll_runs (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    period        date        NOT NULL UNIQUE CHECK (extract(day FROM period) = 1),  -- first day of the month
    status        text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'locked', 'paid')),
    note          text,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    locked_by     bigint      REFERENCES users (id) ON DELETE SET NULL,
    locked_at     timestamptz,
    paid_at       timestamptz,
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);

CREATE TABLE hr_payslips (
    id               bigserial PRIMARY KEY,
    uuid             uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    run_id           bigint        NOT NULL REFERENCES hr_payroll_runs (id) ON DELETE CASCADE,
    employee_id      bigint        NOT NULL REFERENCES hr_employees (id),
    snapshot         jsonb         NOT NULL DEFAULT '{}',   -- name, code, position, department, bank (masked), PAN (masked), UAN, join date
    days_in_month    integer       NOT NULL,
    paid_days        numeric(6,2)  NOT NULL,
    lop_days         numeric(6,2)  NOT NULL DEFAULT 0,
    attendance       jsonb         NOT NULL DEFAULT '{}',   -- present, absent, holidays, weekly offs, leave per type
    gross            numeric(14,2) NOT NULL DEFAULT 0,
    total_deductions numeric(14,2) NOT NULL DEFAULT 0,
    net_pay          numeric(14,2) NOT NULL DEFAULT 0,
    employer_cost    numeric(14,2) NOT NULL DEFAULT 0,
    note             text,
    emailed_at       timestamptz,
    email_error      text,
    calculated_at    timestamptz,
    created_at       timestamptz   NOT NULL DEFAULT now(),
    updated_at       timestamptz   NOT NULL DEFAULT now(),
    version          integer       NOT NULL DEFAULT 1,
    UNIQUE (run_id, employee_id)
);
CREATE INDEX hr_payslips_emp_idx ON hr_payslips (employee_id);

CREATE TABLE hr_payslip_lines (
    id          bigserial PRIMARY KEY,
    payslip_id  bigint        NOT NULL REFERENCES hr_payslips (id) ON DELETE CASCADE,
    pay_head_id bigint        REFERENCES hr_pay_heads (id) ON DELETE SET NULL,
    code        text          NOT NULL,
    name        text          NOT NULL,
    kind        text          NOT NULL CHECK (kind IN ('earning', 'deduction', 'employer')),
    full_amount numeric(14,2),                        -- for a full month (before unpaid days)
    amount      numeric(14,2) NOT NULL DEFAULT 0,
    is_manual   boolean       NOT NULL DEFAULT false, -- entered / changed by hand, kept when recalculated
    on_payslip  boolean       NOT NULL DEFAULT true,
    sort        integer       NOT NULL DEFAULT 0
);
CREATE INDEX hr_payslip_lines_slip_idx ON hr_payslip_lines (payslip_id, sort);

-- a locked or paid payroll month cannot be changed (only e-mail status of the payslips)
CREATE OR REPLACE FUNCTION hr_guard_payroll() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_status text;
BEGIN
    IF TG_TABLE_NAME = 'hr_payslips' THEN
        SELECT status INTO v_status FROM hr_payroll_runs WHERE id = COALESCE(NEW.run_id, OLD.run_id);
        IF v_status IS DISTINCT FROM 'draft' AND v_status IS NOT NULL THEN
            IF TG_OP = 'UPDATE' AND (to_jsonb(NEW) - ARRAY['emailed_at', 'email_error', 'updated_at', 'version'])
                                  = (to_jsonb(OLD) - ARRAY['emailed_at', 'email_error', 'updated_at', 'version']) THEN
                RETURN NEW;
            END IF;
            RAISE EXCEPTION 'The payroll of this month is locked' USING ERRCODE = 'check_violation';
        END IF;
    ELSE
        SELECT r.status INTO v_status FROM hr_payslips p JOIN hr_payroll_runs r ON r.id = p.run_id
         WHERE p.id = COALESCE(NEW.payslip_id, OLD.payslip_id);
        IF v_status IS DISTINCT FROM 'draft' AND v_status IS NOT NULL THEN
            RAISE EXCEPTION 'The payroll of this month is locked' USING ERRCODE = 'check_violation';
        END IF;
    END IF;
    RETURN COALESCE(NEW, OLD);
END;
$$;
CREATE TRIGGER hr_payslips_guard      BEFORE INSERT OR UPDATE OR DELETE ON hr_payslips      FOR EACH ROW EXECUTE FUNCTION hr_guard_payroll();
CREATE TRIGGER hr_payslip_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON hr_payslip_lines FOR EACH ROW EXECUTE FUNCTION hr_guard_payroll();

-- ---------------------------------------------------------------------
-- Versions and audit
-- ---------------------------------------------------------------------
CREATE TRIGGER hr_departments_version        BEFORE UPDATE ON hr_departments        FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_positions_version          BEFORE UPDATE ON hr_positions          FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_groups_version             BEFORE UPDATE ON hr_groups             FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_experience_levels_version  BEFORE UPDATE ON hr_experience_levels  FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_employment_types_version   BEFORE UPDATE ON hr_employment_types   FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_document_types_version     BEFORE UPDATE ON hr_document_types     FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_work_locations_version     BEFORE UPDATE ON hr_work_locations     FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_shifts_version             BEFORE UPDATE ON hr_shifts             FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_employees_version          BEFORE UPDATE ON hr_employees          FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_holidays_version           BEFORE UPDATE ON hr_holidays           FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_leave_types_version        BEFORE UPDATE ON hr_leave_types        FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_leave_requests_version     BEFORE UPDATE ON hr_leave_requests     FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_attendance_version         BEFORE UPDATE ON hr_attendance         FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_pay_heads_version          BEFORE UPDATE ON hr_pay_heads          FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_salaries_version           BEFORE UPDATE ON hr_salaries           FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_expense_categories_version BEFORE UPDATE ON hr_expense_categories FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_expense_claims_version     BEFORE UPDATE ON hr_expense_claims     FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_policies_version           BEFORE UPDATE ON hr_policies           FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_payroll_runs_version       BEFORE UPDATE ON hr_payroll_runs       FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_payslips_version           BEFORE UPDATE ON hr_payslips           FOR EACH ROW EXECUTE FUNCTION erp_bump_version();

CREATE TRIGGER hr_departments_audit        AFTER INSERT OR UPDATE OR DELETE ON hr_departments        FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_positions_audit          AFTER INSERT OR UPDATE OR DELETE ON hr_positions          FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_groups_audit             AFTER INSERT OR UPDATE OR DELETE ON hr_groups             FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_shifts_audit             AFTER INSERT OR UPDATE OR DELETE ON hr_shifts             FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_shift_assignments_audit  AFTER INSERT OR UPDATE OR DELETE ON hr_shift_assignments  FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_employees_audit          AFTER INSERT OR UPDATE OR DELETE ON hr_employees          FOR EACH ROW EXECUTE FUNCTION erp_audit('pan_enc', 'aadhaar_enc', 'bank_account_enc');
CREATE TRIGGER hr_employee_files_audit     AFTER INSERT OR DELETE ON hr_employee_files               FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_holidays_audit           AFTER INSERT OR UPDATE OR DELETE ON hr_holidays           FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_leave_types_audit        AFTER INSERT OR UPDATE OR DELETE ON hr_leave_types        FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_leave_requests_audit     AFTER INSERT OR UPDATE OR DELETE ON hr_leave_requests     FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_leave_ledger_audit       AFTER INSERT OR DELETE ON hr_leave_ledger                 FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_attendance_audit         AFTER INSERT OR UPDATE OR DELETE ON hr_attendance         FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_pay_heads_audit          AFTER INSERT OR UPDATE OR DELETE ON hr_pay_heads          FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_salaries_audit           AFTER INSERT OR UPDATE OR DELETE ON hr_salaries           FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_salary_lines_audit       AFTER INSERT OR UPDATE OR DELETE ON hr_salary_lines       FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_expense_categories_audit AFTER INSERT OR UPDATE OR DELETE ON hr_expense_categories FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_expense_claims_audit     AFTER INSERT OR UPDATE OR DELETE ON hr_expense_claims     FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_policies_audit           AFTER INSERT OR UPDATE OR DELETE ON hr_policies           FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_payroll_runs_audit       AFTER INSERT OR UPDATE OR DELETE ON hr_payroll_runs       FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER hr_payslip_lines_audit      AFTER INSERT OR UPDATE OR DELETE ON hr_payslip_lines      FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- ---------------------------------------------------------------------
-- Starting data (all editable in HR → Settings)
-- ---------------------------------------------------------------------
INSERT INTO hr_employment_types (name, sort) VALUES ('Permanent', 10), ('Probation', 20), ('Contract', 30), ('Intern', 40);
INSERT INTO hr_experience_levels (name, sort) VALUES ('Trainee', 10), ('Junior', 20), ('Mid-level', 30), ('Senior', 40), ('Lead', 50);
INSERT INTO hr_document_types (name, sort) VALUES ('Aadhaar card', 10), ('PAN card', 20), ('Photo', 30), ('Resume / CV', 40),
    ('Offer letter', 50), ('Appointment letter', 60), ('Educational certificates', 70), ('Experience / relieving letter', 80),
    ('Bank proof (cancelled cheque)', 90), ('Address proof', 100), ('Other', 999);
INSERT INTO hr_shifts (name, start_time, end_time, break_minutes, weekly_off, is_default, sort)
    VALUES ('General', '09:30', '18:30', 60, '[{"day":7}]', true, 10);

INSERT INTO hr_leave_types (code, name, color, is_paid, annual_quota, accrual, carry_forward, carry_forward_max, encashable, encash_max, sandwich, allow_negative, sort) VALUES
    ('CL',  'Casual Leave',             '#57ace9', true,  12, 'monthly', false, NULL, false, NULL, false, false, 10),
    ('SL',  'Sick Leave',               '#f59e0b', true,  12, 'yearly',  false, NULL, false, NULL, false, false, 20),
    ('PL',  'Paid Leave',               '#16a34a', true,  15, 'monthly', true,  45,   true,  30,   true,  false, 30),
    ('LWP', 'Leave Without Pay',        '#dc2626', false, 0,  'none',    false, NULL, false, NULL, true,  true,  40),
    ('SPL', 'Special Leave',            '#8b5cf6', true,  0,  'none',    false, NULL, false, NULL, false, true,  50);
UPDATE hr_leave_types SET document_after_days = 2 WHERE code = 'SL';

INSERT INTO hr_pay_heads (code, name, kind, calc, percent, percent_of, prorate, pf_base, esi_base, taxable, sort) VALUES
    ('BASIC',     'Basic',                       'earning',   'fixed',         NULL, '{}',        true,  true,  true,  true,  10),
    ('DA',        'Dearness Allowance',          'earning',   'fixed',         NULL, '{}',        true,  true,  true,  true,  20),
    ('HRA',       'House Rent Allowance',        'earning',   'fixed',         NULL, '{}',        true,  false, true,  true,  30),
    ('CONV',      'Conveyance Allowance',        'earning',   'fixed',         NULL, '{}',        true,  false, true,  true,  40),
    ('MED',       'Medical Allowance',           'earning',   'fixed',         NULL, '{}',        true,  false, true,  true,  50),
    ('SPECIAL',   'Special Allowance',           'earning',   'fixed',         NULL, '{}',        true,  false, true,  true,  60),
    ('OT',        'Overtime',                    'earning',   'manual',        NULL, '{}',        false, false, true,  true,  70),
    ('BONUS',     'Bonus / Incentive',           'earning',   'manual',        NULL, '{}',        false, false, false, true,  80),
    ('ARREARS',   'Arrears',                     'earning',   'manual',        NULL, '{}',        false, false, true,  true,  90),
    ('LEAVE_ENC', 'Leave Encashment',            'earning',   'encashment',    NULL, '{}',        false, false, false, true,  95),
    ('REIMB',     'Reimbursement',               'earning',   'reimbursement', NULL, '{}',        false, false, false, false, 99),
    ('PF',        'Provident Fund',              'deduction', 'pf_employee',   NULL, '{}',        false, false, false, false, 110),
    ('ESI',       'ESI',                         'deduction', 'esi_employee',  NULL, '{}',        false, false, false, false, 120),
    ('PT',        'Professional Tax',            'deduction', 'pt',            NULL, '{}',        false, false, false, false, 130),
    ('TDS',       'Income Tax (TDS)',            'deduction', 'fixed',         NULL, '{}',        false, false, false, false, 140),
    ('ADVANCE',   'Advance / Loan Recovery',     'deduction', 'manual',        NULL, '{}',        false, false, false, false, 150),
    ('OTHER_DED', 'Other Deduction',             'deduction', 'manual',        NULL, '{}',        false, false, false, false, 160),
    ('PF_ER',     'Provident Fund (employer)',   'employer',  'pf_employer',   NULL, '{}',        false, false, false, false, 210),
    ('ESI_ER',    'ESI (employer)',              'employer',  'esi_employer',  NULL, '{}',        false, false, false, false, 220);
UPDATE hr_pay_heads SET is_active = false WHERE code IN ('DA', 'MED');

INSERT INTO hr_expense_categories (name, requires_receipt, sort) VALUES
    ('Travel', true, 10), ('Fuel', true, 20), ('Food', true, 30), ('Mobile / Internet', true, 40), ('Office supplies', true, 50), ('Other', true, 999);
