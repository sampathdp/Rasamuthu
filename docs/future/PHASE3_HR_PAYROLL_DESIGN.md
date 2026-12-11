# Phase 3: HR & Payroll (Design Only)

> **Not implemented.** No payroll calculation exists in the code. **Sri Lankan statutory rates (EPF, ETF, APIT/PAYE, gratuity) are not encoded and must be supplied and confirmed by the company's HR/payroll adviser**, effective-dated like tax rates.

## Existing Phase 1 hooks

- `departments`; `users` (system access is separate from employment).
- `sales_representatives`: will gain `employee_id` (nullable FK). Commissions can be computed from posted sales.
- Accounts 2120 Salaries Payable, 2130 EPF Payable, 2140 ETF Payable, 6510 Salaries and Wages, 6030 Sales Commissions; mappings `salaries_expense`, `salaries_payable`; journal source `payroll`.
- `attachments` (contracts, documents) and `audit_logs`.

## Proposed tables

| Table | Key columns |
|---|---|
| `employees` | ulid, employee_number, user_id (nullable, unique), full name, NIC (unique, encrypted at rest), date_of_birth, join/leave dates, department_id, branch_id, designation_id, employment_type, status, bank details (encrypted), EPF number |
| `designations` | code, name, grade |
| `employee_salary_structures` | employee_id, effective_from/to, basic_salary (amount), allowances JSON or child rows |
| `payroll_components` | code, name, type (earning/deduction/employer_contribution), taxable, epf_applicable, gl_account_id, calculation (fixed/percent/formula) |
| `statutory_rates` | component_id, rate, ceiling, effective_from/to, legal_reference, approved_by (no seeded values) |
| `attendance_records` | employee_id, work_date, check_in/out, source (device/manual), hours, overtime_hours |
| `leave_types`, `leave_balances`, `leave_requests` | entitlement per year, approvals |
| `payroll_periods` | year, month, status (open/processing/approved/paid/closed) |
| `payroll_runs` | ulid, period_id, run_number, status, totals, approved_by, posted stamps |
| `payslips` + `payslip_lines` | run_id, employee_id, component_id, amount, quantity/rate; immutable once approved |
| `employee_loans` / `salary_advances` | principal, instalments, recovery via payroll deduction |
| `commission_rules`, `commission_entries` | rep, period, basis (posted net sales / collections), amount |

## Posting design (source `payroll_run`, event `approval` / `payment`)

| Event | Dr | Cr |
|---|---|---|
| Payroll approval | Salaries and wages (gross), employer contributions expense | Salaries payable (net), EPF payable (employee + employer), ETF payable, tax payable, loan recoveries |
| Salary payment | Salaries payable | Bank |
| Statutory payment | EPF / ETF / tax payable | Bank |

## Privacy

Employee personal and bank data must be encrypted at rest (Laravel encrypted casts), restricted by dedicated permissions (`hr.employees.view_sensitive`), and excluded from audit-log values (redaction list).
