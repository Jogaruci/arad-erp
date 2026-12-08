DROP INDEX IF EXISTS hr_employees_status_idx;
ALTER TABLE hr_employees DROP COLUMN name;
ALTER TABLE hr_employees ADD COLUMN name text GENERATED ALWAYS AS (btrim(first_name || ' ' || COALESCE(last_name, ''))) STORED;
CREATE INDEX hr_employees_status_idx ON hr_employees (status, name);
DROP INDEX IF EXISTS hr_employees_username_uq;
ALTER TABLE hr_employees DROP COLUMN username, DROP COLUMN middle_name, DROP COLUMN nationality, DROP COLUMN passport_no, DROP COLUMN bank_account_type;
