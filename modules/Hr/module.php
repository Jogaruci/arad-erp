<?php

/*
| HR module manifest: employees, documents, ID cards, positions, groups, policies, calendar, shifts,
| attendance, leave, salary, payroll with payslips, reimbursement of expenses, and the employee panel ("My HR").
| An ERP user does not have to be an employee, and an employee does not need any ERP right beyond "My HR".
*/

return [
    'code' => 'hr',
    'name' => 'HR',
    'icon' => 'contact',
    'sort' => 60,
    'version' => '1.0.0',

    'permissions' => [
        'hr.employee.view' => ['HR: view the employee list and employee details (without salary and ID numbers)'],
        'hr.employee.manage' => ['HR: add and edit employees, their documents, ERP accounts, import'],
        'hr.photo.original' => ['HR: see the official photo of employees (others see the picture the employee chose)'],
        'hr.cards.manage' => ['HR: design and print ID cards and business cards'],
        'hr.employee.sensitive' => ['HR: see PAN, Aadhaar and bank account numbers', true],
        'hr.salary.view' => ['HR: see salary structures of employees', true],
        'hr.salary.manage' => ['HR: change salary structures', true],
        'hr.payroll.view' => ['Payroll: see payroll months and payslips of all employees', true],
        'hr.payroll.manage' => ['Payroll: calculate payroll, enter manual amounts, send payslips', true],
        'hr.payroll.approve' => ['Payroll: lock a payroll month and mark it paid', true],
        'hr.leave.view' => ['HR: see leave requests and balances of all employees'],
        'hr.leave.approve' => ['HR: approve leave of any employee (managers approve their team without this right)'],
        'hr.leave.manage' => ['HR: adjust leave balances, close the leave year, encash leave'],
        'hr.attendance.view' => ['HR: see attendance of all employees'],
        'hr.attendance.manage' => ['HR: correct attendance, set work shifts'],
        'hr.expense.view' => ['HR: see expense claims of all employees'],
        'hr.expense.manage' => ['HR: approve any expense claim and mark claims paid'],
        'hr.policy.manage' => ['HR: write and publish policies'],
        'hr.settings.manage' => ['HR: settings (lists, leave types, pay heads, statutory rates, calendar)', true],
        'hr.self.view' => ['My HR: own profile, attendance, leave requests, policies'],
        'hr.self.payslip' => ['My HR: see own salary and payslips'],
        'hr.self.expense' => ['My HR: submit own expense claims'],
    ],

    'navigation' => [
        ['title' => 'HR', 'href' => '/hr', 'icon' => 'Contact', 'group' => 'Modules',
            'permission' => ['hr.employee.view', 'hr.payroll.view', 'hr.leave.view', 'hr.attendance.view', 'hr.expense.view', 'hr.policy.manage', 'hr.settings.manage', 'hr.cards.manage']],
        ['title' => 'My HR', 'href' => '/hr/me', 'icon' => 'UserRound', 'permission' => 'hr.self.view', 'group' => 'Modules'],
    ],

    'roles' => [
        'employee' => [
            'name' => 'Employee',
            'description' => 'Every employee with an ERP account: own HR panel (profile, attendance, leave, expenses, policies). Payslips only with "My HR: see own salary".',
            'permissions' => ['hr.self.view', 'hr.self.expense'],
        ],
        'hr_manager' => [
            'name' => 'HR Manager',
            'description' => 'Employees, documents, leave, attendance, shifts, policies, HR settings.',
            'permissions' => ['hr.employee.*', 'hr.photo.original', 'hr.cards.manage', 'hr.leave.*', 'hr.attendance.*', 'hr.expense.view', 'hr.policy.manage', 'hr.settings.manage', 'hr.salary.view', 'hr.self.*'],
        ],
        'payroll_manager' => [
            'name' => 'Payroll Manager',
            'description' => 'Salary structures, payroll, payslips, reimbursements.',
            'permissions' => ['hr.employee.view', 'hr.employee.sensitive', 'hr.salary.*', 'hr.payroll.*', 'hr.expense.*', 'hr.leave.view', 'hr.attendance.view', 'hr.self.*'],
        ],
    ],

    'settings' => [],
];
