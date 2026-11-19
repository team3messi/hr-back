# Phase 1 Plan: Foundation

**Status:** ✅ Done (2026-11-19). 825 tests passing.
**Scope:** organization & hierarchy, users & roles, employee profiles, contracts & documents, work calendar,
audit log, settings.

---

## 1. Agreed decisions (Q1–Q45, 2026-11-18)

| Area | Decision |
|---|---|
| Departments | Tree (parent department). Fields: `name_ar`, `name_en`, `code`, `parent`, `manager`, `is_active`. One manager per department; one person may manage several departments. |
| Manager's own requests | Go to the parent department's manager; for a top-level department, to **Administration**. |
| Job titles | Managed list (AR + EN). |
| Accounts | `User` (login) separate from `Employee` (HR record), linked 1-to-1. System admin / owner may have no employee record. |
| Login | Email **or** employee number + password. HR creates accounts with a temporary password; it **must be changed** on first login. No self-registration. |
| Password reset | By email link if the user has an email; otherwise HR sets a new temporary password. |
| Auth | Sanctum Bearer tokens; expire after **30 days of inactivity**; "log out from all devices". No 2FA in v1. |
| Leavers | Account disabled, all data kept forever. |
| Roles | `employee`, `hr`, `administration`, `ceo`, `auditor`, `system_admin`, `owner`. Roles stack; every user with an employee record is an `employee`. **Department manager is automatic** (derived from `departments.manager_id`). |
| Permission management | Default permissions per role; admin panel assigns roles to users and toggles permissions per role. Confidentiality rules are hard-wired. HR manages employees and accounts; system admin manages roles and permissions. |
| Employee fields | Employee number (HR enters, unique), fingerprint device ID (separate, optional), `full_name_ar`, `full_name_en` (optional), gender, date of birth, national ID number, phone, email (optional), address, photo, department, job title, hire date, employment type, status. |
| Employment types | Permanent, fixed-term contract, part-time, trainee/intern. |
| Self-service | Employees **view** their own profile only; changes go through HR. |
| Contracts | Stored now (type, start, end, signed file). 30-day alert and renewal workflow come in Phase 7. |
| Financial data | No financial fields yet; the **mechanism** that hides financial fields from department managers is built now. |
| Job history | Dated history of department and job-title changes. |
| Documents | Managed type list with flags `visible_to_manager` and `has_expiry`. PDF/JPG/PNG, max 10 MB. HR uploads; employee views and downloads own. Optional expiry date (alerts later). Soft delete by HR, logged. |
| Schedules | Default company schedule Sat–Thu 08:00–16:00, hours per weekday. Multiple schedules/shifts. Precedence **employee > department > company**. Assignments have effective dates. Night shifts crossing midnight belong to their start day. Date-range override schedules (e.g. Ramadan) for everyone or chosen departments/employees. HR manages all; managers view their staff's schedules. **Onsite only.** |
| Holidays | HR enters manually; single day or range; company-wide; full days. |
| Audit log | Custom append-only table (no package). Logs all creates/updates/deletes (old → new values), logins (success + failed) and document downloads. Visible to `system_admin` + `administration`. Nobody can edit or delete entries. No confidential content stored. |
| Settings | Simple settings table; editable by `system_admin` + `administration`. |
| Language | Arabic + English. Lookup names: `name_ar` required, `name_en` optional (falls back to Arabic). API locale from the `Accept-Language` header, default Arabic. |
| Initial data | Seed only: first `system_admin` account (from `.env`), roles & permissions, default settings, default company schedule. Real departments are created by HR. Fake demo data for development only. |
| API docs | Open in every environment except production. |

---

## 2. Additional decisions (P1–P11, 2026-11-18, all approved)

| # | Question | Decision |
|---|---|---|
| P1 | Weekend setting vs schedules: two places define "working days". | Weekend + holidays (settings) define **company working days**, used for deadlines ("3 working days"). Schedules define **hours** on working days. A schedule cannot place hours on a weekend day. |
| P2 | Spatie's own `roles`/`permissions` tables use integer IDs. | Keep integer IDs for those two internal lookup tables (package default). Users and everything else use UUID v7. |
| P3 | Default permission matrix (who sees and manages what). | Approved as shown in section 4. |
| P4 | Terminating an employee who is currently a department manager. | **Block** it until HR assigns a new manager to that department. |
| P5 | Deactivating a department that still has active employees or active sub-departments. | **Block** it until they are moved. |
| P6 | Contracts with overlapping dates for the same employee. | **Reject** overlaps; contracts form a clean history. |
| P7 | A holiday that falls on a weekend. | Stored as-is; **no automatic compensation day**. |
| P8 | Password rules. | Minimum 8 characters, at least one letter and one number. |
| P9 | Temporary password: typed by HR or generated? | **Generated by the system** and shown to HR **once**. |
| P10 | Login brute-force protection. | 5 failed attempts per minute per login + IP, then a temporary lock (logged). |
| P11 | Employee photo limits. | JPG/PNG, max 2 MB. |

### Decisions made during Stage 1 (2026-11-18/19)

| # | Question | Decision |
|---|---|---|
| S1 | Required employee fields | Required: employee number, Arabic full name, department, job title, hire date, employment type, gender. Everything else optional. |
| S2 | Employee email vs login email | One email: the employee's email is the source, and the linked account always uses it (kept in sync). Accounts without an employee have their own. |
| S3 | Contract type and file | Contract type = employment type. End date required for fixed-term and trainee, optional for permanent and part-time. Signed file optional. |
| S4 | Manager rights in the department tree | A manager has rights over their department's **whole subtree**. |
| S5 | Who may view financial data (once it exists) | `hr` and `administration` only. |
| S6 | Holidays (Q37) | Fixed-date holidays can be marked `repeats_yearly`. |
| S7 | Accounts without an employee record (owner, extra system admin) | Created by `system_admin` only, with a generated temporary password shown once. |
| S8 | Schedule / override for a department with sub-departments | Sub-departments inherit from the **nearest parent** department, then the company. Overrides targeting a department cover its whole subtree. |
| S9 | Department, job title and document type lists | Readable by any logged-in user (for dropdowns; no personal data). |
| S10 | Changing your password | Logs out all **other** devices; the current one stays logged in. |
| S11 | Last system admin | The last active `system_admin` cannot lose that role. |
| S12 | Account list | `GET users` (list/search) for `system_admin` and `hr`. |
| S13 | Re-hire | Not in Phase 1: a terminated employee stays terminated (HR can still correct data). |

### Decisions made during Stage 2 (2026-11-19)

| # | Question | Decision |
|---|---|---|
| S14 | Future-dated terminations / department or job-title changes | **Not allowed.** Dates must be today or in the past; changes take effect when entered. |
| S15 | Employee's own financial data | An employee always sees their **own** financial fields. Managers never see others'; others only with `employees.view_financial`. |
| S16 | Corrections | Hire-date correction moves the first job-history start. Termination date and reason can be corrected after termination (no re-hire). The account display name follows the Arabic full name. Replaced contract files are kept. |
| S17 | File downloads (documents, contract files, photos) | Access is checked, then a 5-minute signed URL is returned as `{"data": {"url", "expires_at"}}` (needed because `<img>` tags cannot send a Bearer token). Document and contract-file downloads audit `document_downloaded`; **photo views are not audited** (S21). Files are stored with the content-detected extension and served with `X-Content-Type-Options: nosniff`. |
| S18 | Login security details | One generic error for every failed login; a dummy hash check prevents timing-based account discovery; throttled attempts audited as `login_throttled`; forgot/reset password limited to 6 requests per minute; new password must differ from the current one. |
| S19 | Role safety | The `employee` role is only for accounts linked to an employee. The `system_admin` role can never lose `roles.manage`. |
| S20 | Calendar details | Yearly holidays recur from their first year onward (29 Feb only in leap years). Overlapping overrides: the most specific wins (employee > department > nearer ancestor > everyone; tie → latest start). Inactive schedules cannot be newly assigned. |
| S21 | Audit of photo views | **Not audited**: photos are not documents, and logging every view would flood the audit log. Access is still permission-checked. |
| S22 | Termination reason | Visible only to the employee and to `employees.view_all` roles. Department managers see the status and date, **not the reason**. |
| S23 | Future hire date | Allowed when creating an employee (preparation before day one). Before the start date, hire-date and department/job-title changes are corrections to the first history entry; after the start, the normal today-or-past rules apply. |

### Decisions made after Phase 1 (2026-11-19)

| # | Question | Decision |
|---|---|---|
| S24 | Login design (frontend teammate's request) | **Replaces Q11.** Login returns a **15-minute access token** (Bearer) and sets a rotating **refresh token** in an `HttpOnly; Secure; SameSite=Strict` cookie (path `/api/v1/auth`). `POST auth/refresh` rotates it; re-use of an old token revokes that login (theft detection), except within a 30-second grace window (two tabs). 30-day inactivity now applies to the refresh token. Changing the password issues new credentials for the current device and logs out all others. Logout works with the cookie alone. Frontend and API must be on the **same site**. |
| S25 | API documentation UI | **Swagger UI** at `/docs/swagger` over the generated OpenAPI document (same access rule as the docs: not in production). |
| S26 | Yearly holidays | A holiday that repeats yearly is **at most 31 days**. Day-scanning calculations stop with a clear error (422) instead of looping when no working day exists. |
| S27 | Editing schedule hours | Hours are **versioned by date**: an edit creates a version with an effective date (today or later once the schedule is in use); past dates keep their old hours. |
| S28 | Changing the weekend | **Refused** while any active schedule has hours on a newly added weekend day; the error lists those schedules. |

---

## 3. Modules and data model

All tables use UUID v7 primary keys (`HasUuids`) except P2. Lookup names are `name_ar` + `name_en`.

| Module (`src/Modules/`) | Tables | Notes |
|---|---|---|
| **Shared** | `audit_logs`, `settings` | `audit_logs` is append-only: a PostgreSQL trigger rejects `UPDATE`/`DELETE`. `Auditable` trait records model changes automatically. Locale middleware. `WorkCalendar` lives in Calendar (below). |
| **Identity** | `users` (rebuilt with UUID), `personal_access_tokens` (UUID morph), Spatie `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` (UUID morph key) | `users`: `employee_id` (nullable, unique), `login_email` (nullable, unique), `password`, `must_change_password`, `is_active`, `last_login_at`. |
| **Organization** | `departments` (`parent_id`, `manager_employee_id`), `job_titles` | Tree with cycle prevention. |
| **Employees** | `employees`, `employee_job_history`, `contracts` | `employees.department_id`, `job_title_id`, `employment_type`, `status` (`active`/`terminated`), `terminated_at`, `termination_reason`, soft deletes. Financial-field hiding via a `$financial` attribute list + Resource filter. |
| **Documents** | `document_types`, `employee_documents` | Files stored on the private disk; downloads via short-lived signed URLs (logged). Soft deletes. |
| **Calendar** | `work_schedules`, `work_schedule_days` (weekday, start, end, `crosses_midnight`), `schedule_assignments` (scope: company/department/employee, `effective_from`, `effective_to`), `schedule_overrides` + `schedule_override_targets` (date range, scope), `holidays` (`starts_on`, `ends_on`) | `WorkCalendar` service: `isWorkingDay`, `scheduleFor(employee, date)`, `addWorkingDays`, `workingDaysBetween`. |

The full Mermaid ERD is added to `docs/ERD.md` in Stage 1.

---

## 4. Default permission matrix (P3, approved)

`✓` = allowed · `own` = own record only · `dept` = automatic, for the departments they manage · `—` = no access.

| Capability | employee | dept manager (auto) | hr | administration | ceo | auditor | system_admin | owner |
|---|---|---|---|---|---|---|---|---|
| View employee profiles | own | dept (non-financial) | ✓ | ✓ | ✓ | — | — | — |
| Create / edit / terminate employees | — | — | ✓ | — | — | — | — | — |
| Create accounts, reset passwords | — | — | ✓ | — | — | — | — | — |
| Assign roles, toggle permissions | — | — | — | — | — | — | ✓ | — |
| Manage departments & job titles | — | — | ✓ | ✓ | — | — | — | — |
| Contracts: view | own | — | ✓ | ✓ | — | — | — | — |
| Contracts: create / edit | — | — | ✓ | — | — | — | — | — |
| Documents: view / download | own | dept (per type flag) | ✓ | ✓ | — | — | — | — |
| Documents: upload / delete | — | — | ✓ | — | — | — | — | — |
| Manage document types | — | — | ✓ | — | — | — | — | — |
| Schedules, overrides, holidays: manage | — | — | ✓ | — | — | — | — | — |
| Schedules: view | own | dept | ✓ | ✓ | — | — | — | — |
| Holidays & working-day calendar: view | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Settings: edit | — | — | — | ✓ | — | — | ✓ | — |
| Audit log: view | — | — | — | ✓ | — | — | ✓ | — |

Because roles stack, an HR person who is also a department manager has both columns' rights.

---

## 5. API endpoints (`/api/v1`)

| Group | Endpoints |
|---|---|
| Auth | `POST auth/login` · `POST auth/logout` · `POST auth/logout-all` · `GET auth/me` · `POST auth/change-password` · `POST auth/forgot-password` · `POST auth/reset-password` |
| Users & roles | `GET roles` · `GET permissions` · `PUT roles/{role}/permissions` · `PUT users/{user}/roles` · `POST users/{user}/temporary-password` |
| Departments | `GET/POST departments` · `GET departments/tree` · `GET/PATCH departments/{id}` · `POST departments/{id}/deactivate` · `POST departments/{id}/activate` |
| Job titles | `GET/POST job-titles` · `PATCH/DELETE job-titles/{id}` |
| Employees | `GET/POST employees` (paginated, filterable) · `GET/PATCH employees/{id}` · `POST employees/{id}/terminate` · `POST employees/{id}/photo` · `GET employees/{id}/job-history` · `GET me/profile` |
| Contracts | `GET/POST employees/{id}/contracts` · `PATCH/DELETE contracts/{id}` |
| Documents | `GET/POST document-types` · `PATCH document-types/{id}` · `GET/POST employees/{id}/documents` · `GET documents/{id}/download` · `DELETE documents/{id}` · `POST documents/{id}/restore` |
| Calendar | `GET/POST schedules` · `GET/PATCH/DELETE schedules/{id}` · `GET/POST schedule-assignments` · `PATCH/DELETE schedule-assignments/{id}` · `GET/POST schedule-overrides` · `PATCH/DELETE schedule-overrides/{id}` · `GET/POST holidays` · `PATCH/DELETE holidays/{id}` · `GET calendar/working-days?from=&to=` · `GET employees/{id}/schedule?date=` |
| Settings | `GET settings` · `PATCH settings` |
| Audit | `GET audit-logs` (filters: user, action, subject, date range) |

All list endpoints are paginated. Every endpoint has feature tests and appears in the OpenAPI docs.

---

## 6. Execution plan (rule A14: lead + 3 workers)

### Stage 1: lead, sequential (shared files and foundations)
1. All Phase 1 **migrations**, **models**, **factories** and **seeders** (shared files are lead-owned).
2. Spatie Permission configured for UUID users; roles & default permissions seeder.
3. Shared: audit log core (`Auditable` trait + append-only trigger), settings service, locale middleware.
4. Module skeletons + service providers registered in `bootstrap/providers.php`.
5. `docs/ERD.md` updated. `composer check` → commit & push.

### Stage 2: three workers in parallel (separate folders, no shared files)

| Worker | Owns | Builds |
|---|---|---|
| **W1: Identity & Audit** | `src/Modules/Identity`, `src/Modules/Shared/Http`, `tests/Feature/Identity`, `tests/Feature/Audit` | Auth endpoints, token inactivity expiry, password flows, login rate limit + login audit, roles/permissions management, audit-log endpoint |
| **W2: Organization & Employees** | `src/Modules/Organization`, `src/Modules/Employees`, `tests/Feature/Organization`, `tests/Feature/Employees` | Departments (tree, activate/deactivate), job titles, employees CRUD, termination, job history, contracts, automatic manager rights, financial-field hiding |
| **W3: Documents & Calendar** | `src/Modules/Documents`, `src/Modules/Calendar`, `tests/Feature/Documents`, `tests/Feature/Calendar`, `tests/Unit/Calendar` | Document types, upload/download/delete/restore, schedules, assignments, overrides, holidays, `WorkCalendar` service, settings endpoints |

Workers' routine questions are answered by the lead from `CLAUDE.md`; business or architecture questions are escalated to the project owner.

### Stage 3: lead (integration)
1. Review all worker code against `CLAUDE.md`.
2. Update `README.md`, `docs/PROGRESS.md`, `docs/ERD.md`, `docs/SYSTEM_STUDY.md`.
3. Check the OpenAPI docs and do a smoke test.
4. `composer check` → commit & push (`hr-back`, then root `HR`).

---

## 7. Testing focus

- **Permissions:** every endpoint × every role (allowed and forbidden), including the automatic department-manager scope.
- **Privacy:** managers never receive financial fields or documents whose type is hidden from managers.
- **Audit:** entries for every change, login and download; `UPDATE`/`DELETE` on `audit_logs` fails at database level.
- **WorkCalendar:** weekends, holidays, ranges, precedence (employee > department > company), effective dates,
  Ramadan overrides, night shifts.
- **Auth:** login by email and by employee number, forced password change, 30-day inactivity expiry, logout-all,
  rate limit, disabled accounts.
- **Edge cases:** tree cycles, duplicate employee numbers / fingerprint IDs, P4–P6 rules.
