DROP TABLE IF EXISTS hr_payslip_lines, hr_payslips, hr_payroll_runs, hr_policy_acks, hr_policies, hr_expense_files, hr_expense_claims,
    hr_expense_categories, hr_salary_lines, hr_salaries, hr_pay_heads, hr_attendance, hr_attendance_punches, hr_leave_ledger, hr_leave_days,
    hr_leave_requests, hr_leave_types, hr_holidays, hr_shift_assignments, hr_employee_files, hr_employee_approvers, hr_employees,
    hr_shifts, hr_work_locations, hr_document_types, hr_employment_types, hr_experience_levels, hr_groups, hr_positions, hr_departments CASCADE;
DROP SEQUENCE IF EXISTS hr_employee_code_seq;
DROP FUNCTION IF EXISTS hr_guard_payroll(), hr_assign_number(), hr_assign_employee_code();
