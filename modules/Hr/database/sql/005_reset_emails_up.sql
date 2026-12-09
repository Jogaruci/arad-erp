-- Which employee e-mails also receive the password reset link (and the login code) of the employee's ERP account.
ALTER TABLE hr_employees
    ADD COLUMN reset_work_email     boolean NOT NULL DEFAULT false,
    ADD COLUMN reset_personal_email boolean NOT NULL DEFAULT false;
