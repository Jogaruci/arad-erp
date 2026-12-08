-- Username (login name, e.g. from the old HR system), middle name and a few more employee fields.
ALTER TABLE hr_employees
    ADD COLUMN username          text,
    ADD COLUMN middle_name       text,
    ADD COLUMN nationality       text,
    ADD COLUMN passport_no       text,
    ADD COLUMN bank_account_type text;
CREATE UNIQUE INDEX hr_employees_username_uq ON hr_employees (upper(username)) WHERE username IS NOT NULL;

-- full name with the middle name
DROP INDEX IF EXISTS hr_employees_status_idx;
ALTER TABLE hr_employees DROP COLUMN name;
ALTER TABLE hr_employees ADD COLUMN name text GENERATED ALWAYS AS (
    btrim(regexp_replace(first_name || ' ' || COALESCE(middle_name, '') || ' ' || COALESCE(last_name, ''), '\s+', ' ', 'g'))) STORED;
CREATE INDEX hr_employees_status_idx ON hr_employees (status, name);
