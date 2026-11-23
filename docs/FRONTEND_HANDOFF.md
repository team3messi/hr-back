# Frontend handoff: what each account type sees and does

**For:** the hr-front developer. **Generated from the code on 2026-11-21** (commit after `4c5d150`), not from memory:
- **Allowed / refused** cells come from a probe that called every `/api/v1` route as each account type against a test
  database (empty body for writes: authorization runs before validation, so 403 vs 422 is the real access answer).
- **Hidden fields** compare the JSON each account receives for the same record.
- **Permissions** come from `src/Modules/Identity/Enums/Role.php`; notifications from `lang/en/*.php` and their senders.

Read with: `docs/FRONTEND_GUIDE.md` (per module: flows, button rules, statuses), `CHANGELOG.md` (2026-11-21 security review fixes),
`docs/openapi.json` (every field). **Every record carries `abilities`** (Phase 10, F3): show each action button from its flag (table "abilities" below);
the flag column of each account's action table names it.

**Legend:** ✓ allowed · ✗ refused (403, or 404 where hidden) · ✓* the role passes, but a per-record rule runs after
validation (e.g. not your own record, wrong status): the button can still be refused for a given record.
For `employees/{employee}/…`: **self / own team / other employee**.

## Contents

- [Employee](#employee)
- [Department head (derived)](#department-head-derived)
- [HR (Administration & HR)](#hr-administration--hr)
- [Department head + HR (stacked)](#department-head--hr-stacked)
- [CEO](#ceo)
- [Deputy CEO](#deputy-ceo)
- [System admin](#system-admin)
- [Storekeeper](#storekeeper)
- [Common: auth, errors, pagination, security changes, Phase 10](#common)
- [Report: records the probe couldn't build, and leftovers](#report)

## Default permissions (from code)

| Role | Permissions |
|---|---|
| employee | none (self-service only) |
| hr | `employees.view_all`, `employees.manage`, `employees.view_financial`, `accounts.manage`, `organization.manage`, `contracts.view_all`, `contracts.manage`, `documents.view_all`, `documents.manage`, `document_types.manage`, `schedules.view_all`, `schedules.manage`, `settings.manage`, `audit.view`, `leave_types.manage`, `leave.view_all`, `leave_balances.manage`, `leave.record_any_date`, `approval_chains.manage`, `delegations.manage`, `requests.view_all`, `fault_reports.manage`, `attendance.view_all`, `attendance.manage`, `attendance.devices`, `store.manage_catalog`, `store.adjust_stock`, `store.view_all`, `custody.view_all`, `custody.write_off`, `inventory.manage`, `roles.grant_storekeeper`, `evaluations.view_all`, `evaluations.respond`, `performance.manage`, `department_reports.view_all`, `letters.templates.manage`, `thank_you.draft`, `warnings.manage`, `contracts.renewals.manage`, `circulars.publish_org`, `circulars.view_all`, `memos.view_all`, `issues.manage` |
| ceo | `employees.view_all`, `attendance.view_all`, `thank_you.draft`, `thank_you.approve` |
| deputy_ceo | `employees.view_all`, `attendance.view_all`, `warnings.decide`, `contracts.renewals.decide`, `performance.monitor` |
| system_admin | `roles.manage`, `settings.manage`, `audit.view` |
| storekeeper | `store.manage_catalog`, `store.receive_stock`, `store.handover`, `store.view_all`, `custody.view_all`, `custody.manage` |

Sensitive permissions (only the CEO grants them): `employees.view_all`, `employees.view_financial`, `employees.manage`, `accounts.manage`, `roles.manage`, `audit.view`, `evaluations.*`, `performance.*`, `department_reports.view_all`, `warnings.*`, `thank_you.*`, `letters.templates.manage`, `contracts.*`, `documents.view_all`, `leave.view_all`, `requests.view_all`, `memos.view_all`, `circulars.view_all`, `approval_chains.manage`, `attendance.manage`, `leave.record_any_date`, `delegations.manage`, `roles.grant_storekeeper`, `attendance.devices`, `organization.manage`.



## abilities (Phase 10, F3)

`true` ⇔ calling that action now, with a valid body, succeeds (same rule as the endpoint; never depends on the body; no
flag exists for a record you can't see).

| Resource | Flags |
|---|---|
| Leave request | `withdraw`, `cancel`, `shorten`, `attachments` |
| Approval inbox row (`approvals/inbox`) | `approve`, `reject` |
| Requests feed row | `decide`, `withdraw`, `cancel` |
| Administrative need | `withdraw` |
| Fault report | `status` |
| Fingerprint correction | `withdraw` |
| Item request | `withdraw`, `close`, `lines`, `handovers` |
| Handover | `acknowledge`, `attachments`, `view_print_link` |
| Custody record | `return`, `transfer`, `write_off` |
| Attendance device | `update`, `approve` |
| Quarantined punch (list row) | `release`, `void` |
| Schedule override (list row) | `update`, `delete`, `approve`, `reject`, `withdraw` |
| Termination request (list row) | `approve`, `reject`, `cancel` |
| Password-reset request (list row) | `approve`, `reject`, `cancel` |
| User account | `activate`, `deactivate`, `temporary_password`, `roles` |
| Warning | `record`, `dismiss`, `respond`, `propose`, `decide`, `inform`, `signed_copy`, `view_pdf_link` |
| Thank-you letter | `update`, `cancel`, `approve`, `acknowledge`, `signed_copy`, `view_pdf_link` |
| Contract renewal case | `recommend`, `decide`, `inform` |
| Evaluation | `scores`, `submit`, `exclude`, `reopen`, `reassign`, `acknowledge`, `comment`, `hr_response` |
| Circular | `acknowledge`, `withdraw`, `view_recipients` |
| Memo | `withdraw` |
| Issue | `status` |
| Complaint (every view) | `raise`, `forward`, `take`, `assign`, `close`, `disclose`, `messages`, `attachments`, `view_messages`, `view_attachments`, `view_access_log` |

---

## Employee

Every account linked to an employee record has the `employee` role. No permissions; self-service only.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| My profile, my file (documents, contracts, job history) | ✔ | Self only (`me/profile`, `employees/{own id}/…`) | 200 |
| My attendance | ✔ | Own punches, days, monthly summary; fingerprint corrections | 200 |
| My leave and balances | ✔ | Own requests and balances | 200 |
| My requests (needs, item requests, memos, fault reports) | ✔ | Own records only | 200 |
| Store catalog and my item requests | ✔ | Availability only (no quantities) | 200 |
| My custody | ✔ | Own custody; inventory counts only when assigned as counter | 200 |
| Complaints (file, mine) | ✔ | Own complaints only | 200 |
| My evaluations | ✔ | Own monthly forms (acknowledge, comment) | 200 |
| My letters (thank-you, warning cases about me) | ✔ | Own only | 200 |
| Circulars received, issues | ✔ |  | 200 |
| Notifications | ✔ |  | 200 |
| Approvals inbox | ✔ | Usually empty: approval steps target managers / HR; show it, let it be empty (chains are configurable) | 200 |
| Delegations | – | Nothing to delegate without approvals (the API accepts the call, the UI shouldn't offer it) | 200 |
| Users & roles, password resets | – | No permission; the reset list answers an empty list | 200 |
| Department reports | – | Managers and HR only (the list answers empty) | 200 |
| Complaint delegations | – | CEO only (the list answers empty) | 200 |
| Organization admin, team, employees admin, schedules, attendance admin, settings, audit log, terminations, contract renewals | – | No permission (403/404); the departments tree is used only in pickers | 200, 403/404 |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees/{employee}` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✗ / ✗ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✗ / ✗ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✗ / ✗ |  |
| Leave | `leave-requests` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✗ / ✗ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✗ / ✗ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ | `below_min`, `current_stock`, `min_stock` |
| Store | `item-requests` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✗ / ✗ |  |
| Custody | `inventory-counts` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✗ / ✗ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Employee file of others | Not readable at all (403) |
| Restricted leave types | Visible on its own leave (it is the employee) |
| Store item quantities | `current_stock`, `min_stock`, `below_min` absent; only `availability` |
| Complaints | Only its own; never the handler notes or the access log (404) |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Delegations | `POST delegations` | ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Fault reports | `POST fault-reports` | ✓ | — |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Store | `POST item-requests` | ✓ | — |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: hr account | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: system admin | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✗ 403 · decide (proposed) ✗ 403 · read ✓ |
| Renewal case (about an employee) | recommend (opened) ✗ 404 · decide (recommended) ✗ 404 · read ✗ 404 |
| Termination request (pending, of an HR member) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Password reset request (pending, ordinary account without email) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✓ · take ✗ 403 · forward ✗ 403 · raise ✓ (422: The level field is required.) · assign ✗ 403 · close ✗ 403 · disclose ✗ 403 · read messages ✓ · post message ✓ (422: The body field is required.) · attachments ✓ · access-log ✗ 404 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Own requests | `approval.approved` · `approval.rejected` · `approval.completed` · `approval.escalated` · `approval.withdrawn` · `approval.cancelled` · `approval.submitted_on_behalf` (a manager submitted for you) | Type, requester, decision note when given |
| Attendance | `attendance_absent.employee` · `attendance_incomplete.employee(_no_deadline)` | Date; correction deadline |
| Leave | `leave_recorded.employee` · `leave_refunded.all` · `leave_attachment_missing.requester` | Type (masked rules below), dates, reason |
| Store & custody | `store.handover_recorded` (acknowledge receipt) · `custody.count_due / count_reminder / count_overdue` (when you are the counter) | Request / count link |
| Complaints | `complaint_complainant_update` · `complaint_closed` · `complaint_disclosed` | Reference only; push shows `kind: "confidential"` and a generic text |
| Evaluations | `evaluation_submitted` · `evaluation_acknowledgment_due` · `evaluation_responded` | Month; generic on push |
| Letters | `thank_you_issued` · `warning_recorded` · `warning_informed` · `contract_renewal.informed` | Case link; generic on push |
| Other | `circular.published / withdrawn / ack_reminder` · `fault_report.status_changed` · `issue.status_changed` · `identity.temporary_password_issued` | Title, number, status |

#### 5. Special rules

- **Never acts on its own records** through admin endpoints (contract, job, department, punches, leave recording): 403.
- Sees its own file, attendance, leave, custody and requests only: other employees answer 403 (404 for evaluations, year summaries and request history).
- **Restricted leave types** (sick, maternity) are its own business: it sees them on its own records; its manager sees only "Leave".
- Complaints: sees the complaints it filed; anything else is **404**. When a handler discloses an outcome to it, it is notified (`complaint_disclosed`).
- An email change stays **pending** until the new address confirms (`POST auth/confirm-email`).

---

## Department head (derived)

Not a role: any account whose employee manages a department (`managed_department_ids` non-empty, **including sub-departments**). Usually `employee` only. Probe account: the IT manager; "own team" = an IT employee.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Everything an employee sees | ✔ |  | — |
| My team: employees, attendance, leave calendar, team balances, request history | ✔ | Subtree of `managed_department_ids` only | 200 |
| Approvals inbox and my decisions | ✔ | Its approval steps | 200 |
| Delegations | ✔ | Delegate its approvals while away | 200 |
| Evaluations to fill, department reports | ✔ | Monthly forms of its team; the department report | 200 |
| Warnings: recommend for the team | ✔ | Recommend only; HR records, the Deputy decides | 200 |
| Complaints: handling (manager channel) | ✔ | Complaints routed to it as the frozen manager | 200 |
| Store: team item requests, department custody follow-up, counts | ✔ |  | 200 |
| Circulars: publish to my department | ✔ |  | 200 |
| Users & roles, complaint delegations, settings, audit log, terminations, contract renewals, schedules / attendance admin | – | No permission | 200, 403/404 |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees` | ✓ | `termination_reason` |
| Employees | `employees/{employee}` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✗ / ✗ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✓ / ✗ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✓ / ✗ |  |
| Leave | `leave-balances` | ✓ |  |
| Leave | `leave-requests` | ✓ |  |
| Leave calendar | `leave-calendar` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✓ / ✗ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✓ / ✗ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✓ / ✗ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ | `below_min`, `current_stock`, `min_stock` |
| Store | `item-requests` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✓ / ✗ |  |
| Custody | `inventory-counts` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✓ / ✗ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Financial fields of staff | None exist today (`Employee::FINANCIAL_ATTRIBUTES` is empty; payroll out of scope). The filter already hides them from managers: shown only to the employee and `employees.view_financial` (HR) |
| Salary (F6) | `current_salary` / contract `salary` **absent** (employee themself and HR only). Exception (M-6): the decider of an open renewal or termination case sees that one employee's `current_salary` on the case while it awaits their decision |
| `termination_reason` | Absent for its staff (employee and `employees.view_all` only) |
| Restricted leave types (sick, maternity) | `leave_type` = `{id: null, code: null, name: "Leave"}`, `reason: null`, restricted attachments only `{id, restricted}`; everywhere (lists, details, balances, history, quote, department report, notifications); a restricted type filter is ignored |
| Store item quantities | Absent (no `store.view_all`) |
| Complaints | Only those routed to it (manager channel, frozen at filing) or that it filed (404 otherwise) |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Delegations | `POST delegations` | ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Fault reports | `POST fault-reports` | ✓ | — |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Store | `POST item-requests` | ✓ | — |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: hr account | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: system admin | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✗ 403 · decide (proposed) ✗ 403 · read ✓ |
| Renewal case (about an employee) | recommend (opened) ✗ 404 · decide (recommended) ✗ 404 · read ✗ 404 |
| Termination request (pending, of an HR member) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Password reset request (pending, ordinary account without email) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✓ · take ✓ · forward ✓ · raise ✓ (422: The level field is required.) · assign ✓ (422: The user id field is required.) · close ✓ (422: The closing note field is required.) · disclose ✓ (422: The disclose to field is required.) · read messages ✓ · post message ✓ (422: The body field is required.) · attachments ✓ · access-log ✓ |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Approvals | `approval.step_activated` · `approval.step_reminded` · `approval.escalated_from_you` | Type, requester, step |
| Team attendance | `attendance_absent.manager` · `attendance_lateness.manager` | Employee, date / minutes vs threshold |
| Team leave | `leave_recorded.manager` · `leave_attachment_missing.approver` | Leave type **masked** for restricted types |
| Evaluations & reports | `performance.month_end` · `performance.reminder` · `evaluation_objection` · `evaluation_responded_evaluator` · `evaluation_reopened` | Month, employee; generic on push |
| Custody | `custody.follower_vacant` | Department |
| Warnings it recommended | `warning_dismissed` · `warning_closed_for_recommender` | Case link |
| Complaints it handles (manager channel) | `complaint_needs_attention` · `complaint_handler_update` · `complaint_overdue` | Reference only |
| + everything an employee gets |  |   |

#### 5. Special rules

- Sees **its subtree**: team members' file, attendance, leave, custody, request history and evaluations; never other departments (403).
- **Restricted leave types are masked**: `leave_type` shows as plain "Leave" (`id: null`) in lists, details, balances, history, the department report and notifications; a restricted type filter is ignored (H-17).
- Can't appoint itself manager, move an employee into its own reach, or decide its **own** requests/evaluations (403/422).
- Evaluates its team monthly; the evaluated employee can object; HR responds. A form it may not see is **404**.
- Complaints routed to the manager channel go to the manager **frozen at filing** (H-30): a manager appointed later never sees them; a complaint against the manager goes to HR.
- A manager on leave keeps deciding (V12); delegation is available (`POST delegations`).

---

## HR (Administration & HR)

Role `hr`. Probe account: an HR member in a department it does **not** manage. Default permissions: `employees.view_all`, `employees.manage`, `employees.view_financial`, `accounts.manage`, `organization.manage`, `contracts.view_all`, `contracts.manage`, `documents.view_all`, `documents.manage`, `document_types.manage`, `schedules.view_all`, `schedules.manage`, `settings.manage`, `audit.view`, `leave_types.manage`, `leave.view_all`, `leave_balances.manage`, `leave.record_any_date`, `approval_chains.manage`, `delegations.manage`, `requests.view_all`, `fault_reports.manage`, `attendance.view_all`, `attendance.manage`, `attendance.devices`, `store.manage_catalog`, `store.adjust_stock`, `store.view_all`, `custody.view_all`, `custody.write_off`, `inventory.manage`, `roles.grant_storekeeper`, `evaluations.view_all`, `evaluations.respond`, `performance.manage`, `department_reports.view_all`, `letters.templates.manage`, `thank_you.draft`, `warnings.manage`, `contracts.renewals.manage`, `circulars.publish_org`, `circulars.view_all`, `memos.view_all`, `issues.manage`.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Everything an employee sees | ✔ |  | — |
| Employees admin (create, edit, terminate, contracts, documents) | ✔ | Never its own records | 200, 403/404 |
| Organization (departments, job titles) | ✔ |  | 200 |
| Schedules, holidays, overrides, leave types, entitlements, approval chains, delegations (all) | ✔ | Past overrides need a second person | 200 |
| Leave admin (all requests, record any date, balances) | ✔ | Sees restricted types | 200 |
| Attendance admin (imports, unmatched, punches, devices, quarantine) | ✔ | Devices need a second person's approval | 200 |
| Store and custody admin (catalog, stock, write-offs, counts) | ✔ |  | 200 |
| Complaints (HR channel) | ✔ | Except where it is a party | 200 |
| Evaluations (all, criteria, reopen / reassign, HR responses), department reports | ✔ |  | 200 |
| Letters: templates, thank-you drafts; warnings (record, propose); contract renewals (recommend, inform) | ✔ | Never decides | 200 |
| Circulars (publish org-wide), memos, issues (manage), fault reports (manage) | ✔ |  | 200 |
| Terminations (submit; cancel its own) | ✔ | Protected accounts wait for the CEO / Deputy | 200 |
| Users & roles: accounts of ordinary employees, grant storekeeper; password reset requests (submit, cancel) | ✔ | Never sensitive accounts | 200 |
| Settings, audit log (all values) | ✔ |  | 200 |
| Complaint delegations | – | CEO only | — |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Settings | `settings` | ✓ |  |
| Audit log | `audit-logs` | ✓ |  |
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Users & roles | `users` | ✓ |  |
| Users & roles | `users/{user}` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees` | ✓ |  |
| Employees | `employees/{employee}` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✓ / ✓ |  |
| Terminations | `termination-requests` | ✓ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✓ / ✓ |  |
| Documents | `documents/{document}/download` | ✓ |  |
| Schedules & calendar | `schedules` | ✓ |  |
| Schedules & calendar | `schedules/{schedule}` | ✓ |  |
| Schedules & calendar | `schedule-assignments` | ✓ |  |
| Schedules & calendar | `schedule-overrides` | ✓ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Approval chains | `approval-chains` | ✓ |  |
| Approval chains | `approval-chains/{approvalChain}` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✓ / ✓ |  |
| Leave | `leave-balances` | ✓ |  |
| Leave | `leave-requests` | ✓ |  |
| Leave | `leave-requests/{leaveRequest}` | ✓ |  |
| Leave calendar | `leave-calendar` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Fault reports | `fault-reports/{faultReport}` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Requests | `administrative-needs/{administrativeNeed}` | ✓ |  |
| Files | `attachments/{attachment}/download` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✓ / ✓ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✓ / ✓ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Attendance | `attendance/corrections/{correction}` | ✓ |  |
| Attendance | `attendance/devices` | ✓ |  |
| Attendance | `attendance/devices/{device}` | ✓ |  |
| Attendance | `attendance/imports` | ✓ |  |
| Attendance | `attendance/unmatched-punches` | ✓ |  |
| Attendance | `attendance/quarantined-punches` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ |  |
| Store | `store/items/{item}/units` | ✓ |  |
| Store | `store/items/{item}/movements` | ✓ |  |
| Store | `item-requests` | ✓ |  |
| Store | `item-requests/{itemRequest}` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Store | `handovers/{handover}` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/termination-checks` | ✓ / ✓ / ✓ |  |
| Organization | `departments/{department}/custody` | ✓ |  |
| Custody | `custody` | ✓ |  |
| Custody | `custody/{custody}` | ✓ |  |
| Custody | `custody-returns` | ✓ |  |
| Inventory schedules | `inventory-schedules` | ✓ |  |
| Custody | `inventory-counts` | ✓ |  |
| Custody | `inventory-counts/{count}` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✓ / ✓ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `letter-templates` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Contract renewals | `contract-renewals` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Financial fields, salary | Visible (`employees.view_financial`) |
| Restricted leave types | Visible (`leave.view_all`) |
| `termination_reason` | Visible |
| Complaints where it is a party | Invisible (404) |
| Audit log values | Visible |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Settings | `PATCH settings` | ✓ | — |
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Users & roles | `PUT users/{user}/roles` | ✓ | `roles` |
| Organization | `POST departments` | ✓ | — |
| Organization | `PATCH departments/{department}` | ✓ | `update` |
| Organization | `POST departments/{department}/deactivate` | ✓ | `deactivate` |
| Organization | `POST departments/{department}/activate` | ✓ | `activate` |
| Organization | `POST job-titles` | ✓ | — |
| Organization | `PATCH job-titles/{jobTitle}` | ✓ | `update` |
| Employees | `POST employees` | ✓ | — |
| Employees | `PATCH employees/{employee}` | ✗ / ✓ / ✓ | `update` |
| Employees | `POST employees/{employee}/terminate` | ✗ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/photo` | ✓ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/contracts` | ✗ / ✓ / ✓ | — |
| Contracts | `PATCH contracts/{contract}` | ✓ | `update` |
| Documents | `POST document-types` | ✓ | — |
| Documents | `PATCH document-types/{documentType}` | ✓ | `update` |
| Employees | `POST employees/{employee}/documents` | ✓ / ✓ / ✓ | — |
| Documents | `POST documents/{document}/restore` | ✓ | — |
| Schedules & calendar | `POST schedules` | ✓ | — |
| Schedules & calendar | `PUT schedules/{schedule}` | ✓ | `update` |
| Schedules & calendar | `PATCH schedules/{schedule}` | ✓ | `update` |
| Schedules & calendar | `POST schedule-assignments` | ✓ | — |
| Schedules & calendar | `PUT schedule-assignments/{assignment}` | ✓ | `update` |
| Schedules & calendar | `PATCH schedule-assignments/{assignment}` | ✓ | `update` |
| Schedules & calendar | `POST schedule-overrides` | ✓ | — |
| Schedules & calendar | `PUT schedule-overrides/{override}` | ✓ | `update` |
| Schedules & calendar | `PATCH schedule-overrides/{override}` | ✓ | `update` |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | `approve` |
| Schedules & calendar | `POST holidays` | ✓ | — |
| Schedules & calendar | `PUT holidays/{holiday}` | ✓ | `update` |
| Schedules & calendar | `PATCH holidays/{holiday}` | ✓ | `update` |
| Approval chains | `PATCH approval-chains/{approvalChain}` | ✓ | `update` |
| Approval chains | `PUT approval-chains/{approvalChain}/steps` | ✓ | — |
| Delegations | `POST delegations` | ✓ | — |
| Delegations | `POST delegations/{delegation}/revoke` | ✓ | — |
| Leave | `POST leave-types` | ✓ | — |
| Leave | `PATCH leave-types/{leaveType}` | ✓ | `update` |
| Leave | `PUT leave-types/{leaveType}/entitlements` | ✓ | — |
| Employees | `POST employees/{employee}/leave-entitlements` | ✗ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/leave-balances/opening` | ✗ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/leave-balances/adjustments` | ✗ / ✓ / ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Leave | `POST leave-requests/{leaveRequest}/cancel` | ✓ | `cancel` |
| Leave | `POST leave-requests/{leaveRequest}/shorten` | ✓ | `shorten` |
| Leave | `POST leave-requests/{leaveRequest}/attachments` | ✓ | `attachments` |
| Fault reports | `POST fault-reports` | ✓ | — |
| Fault reports | `POST fault-reports/{faultReport}/status` | ✓ | `status` |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/punches` | ✓ | — |
| Attendance | `PATCH attendance/punches/{punch}` | ✓ | `update` |
| Attendance | `POST attendance/punches/{punch}/void` | ✓ | `void` |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Attendance | `POST attendance/devices` | ✓ | — |
| Attendance | `PATCH attendance/devices/{device}` | ✓ | `update` |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | `approve` |
| Attendance | `POST attendance/imports` | ✓ | — |
| Attendance | `POST attendance/unmatched-punches/link` | ✓ | — |
| Attendance | `POST attendance/quarantined-punches/release-batch` | ✓ | — |
| Attendance | `POST attendance/quarantined-punches/{punch}/release` | ✓ | `release` |
| Attendance | `POST attendance/quarantined-punches/{punch}/void` | ✓ | `void` |
| Store | `POST store/categories` | ✓ | — |
| Store | `PATCH store/categories/{category}` | ✓ | `update` |
| Store | `POST store/items` | ✓ | — |
| Store | `PATCH store/items/{item}` | ✓ | `update` |
| Store | `POST store/adjustments` | ✓ | — |
| Store | `POST store/write-offs` | ✓ | — |
| Store | `POST item-requests` | ✓ | — |
| Store | `POST item-requests/{itemRequest}/close` | ✓ | `close` |
| Organization | `PUT departments/{department}/custody-follower` | ✓ | — |
| Custody | `POST custody/{custody}/write-off` | ✓ | `write_off` |
| Custody | `POST custody-returns/{return}/decision` | ✓ | — |
| Inventory schedules | `POST inventory-schedules` | ✓ | — |
| Inventory schedules | `PATCH inventory-schedules/{schedule}` | ✓ | `update` |
| Custody | `POST inventory-counts/{count}/review` | ✓ | — |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Evaluations | `POST evaluation-criteria` | ✓ | — |
| Letters | `POST letter-templates` | ✓ | — |
| Letters | `POST thank-you-letters` | ✓ | — |
| Warnings | `POST warnings` | ✓ | — |
| Circulars | `POST circulars` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✓ · activate (disabled) ✓ · temporary-password ✓ |
| Account: hr account | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: system admin | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✓ (422: This step is not possible in the case's current status.) · decide (proposed) ✗ 403 · read ✓ |
| Renewal case (about an employee) | recommend (opened) ✓ · decide (recommended) ✗ 403 · read ✓ |
| Termination request (pending, of an HR member) | approve ✗ 403 · reject ✗ 403 · cancel ✓ |
| Password reset request (pending, ordinary account without email) | approve ✗ 403 · reject ✗ 403 · cancel ✓ |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✗ 404 · take ✗ 404 · forward ✗ 404 · raise ✗ 404 · assign ✗ 404 · close ✗ 404 · disclose ✗ 404 · read messages ✗ 404 · post message ✗ 404 · attachments ✗ 404 · access-log ✗ 404 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Approvals | `approval.step_*` for HR steps (default chain: department head → hr) | Type, requester |
| Leave | `leave_cancelled.hr` · `leave_attachment_missing.approver` | Requester, type, dates |
| Store & custody | `store.stock_below_minimum` · `custody.terminated_with_custody` | Item / employee |
| Evaluations & reports | `performance.escalated` (late departments) · `performance.report_submitted` (`department_reports.view_all`) · `evaluation_objection` | Month, department |
| Complaints (HR channel) | `complaint_needs_attention` · `complaint_handler_update` · `complaint_overdue` | Reference only |
| Warnings | `warning_recommended` · `warning_responded` · `warning_window_closed` · `warning_decided` | Case link |
| Renewals | `contract_renewal.opened` · `remind_hr` · `decided` · `remind_inform` · `decision_seat_vacant` | Employee, contract end |
| Accounts it requested | `identity.reset_request_approved / rejected` · `employees.termination_decided` | Who decided |
| Other | `fault_report.submitted` · `circular.*` · `issue.status_changed` + everything an employee gets |  |

#### 5. Special rules

- **Never on its own records**: its contract, job, department, hire date, fingerprint, custody, leave, punches, quarantine releases and schedule overrides covering itself: 403/422 (H-04, G-10).
- **Two-person rules** (another HR member, the CEO or the Deputy approves; never the requester): past schedule overrides (any target, H-31/H-32 → **202 pending**), new attendance devices or IP changes (G-46), resets of accounts **without email** (H-01 → **202 pending**), a first email on a used account (**202**).
- Sensitive accounts (hr, system_admin, ceo, deputy_ceo): HR can't change their email (server command) and a no-email sensitive account can't get a reset (422 `identity.sensitive_needs_email`).
- Terminating an HR member, a system admin, the CEO or the Deputy answers **202** and waits for the CEO / Deputy (V19).
- Grants only `storekeeper` (never to itself); protected roles are the CEO's.
- Sees **all** values in the audit log (the system admin sees them hidden). Complaints are never in the audit log.
- Complaints: handles the HR channel, except where it is a party or sits inside the accused manager's subtree (then **404**). A complaint nobody in HR may handle waits with no handler (V22).

---

## Department head + HR (stacked)

An HR member who also manages a department (probe: the HR department's manager). Union of both sections, with the self rules applying on both sides.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Union of **HR** and **Department head** | ✔ |  | — |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Settings | `settings` | ✓ |  |
| Audit log | `audit-logs` | ✓ |  |
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Users & roles | `users` | ✓ |  |
| Users & roles | `users/{user}` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees` | ✓ |  |
| Employees | `employees/{employee}` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✓ / ✓ |  |
| Terminations | `termination-requests` | ✓ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✓ / ✓ |  |
| Documents | `documents/{document}/download` | ✓ |  |
| Schedules & calendar | `schedules` | ✓ |  |
| Schedules & calendar | `schedules/{schedule}` | ✓ |  |
| Schedules & calendar | `schedule-assignments` | ✓ |  |
| Schedules & calendar | `schedule-overrides` | ✓ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Approval chains | `approval-chains` | ✓ |  |
| Approval chains | `approval-chains/{approvalChain}` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✓ / ✓ |  |
| Leave | `leave-balances` | ✓ |  |
| Leave | `leave-requests` | ✓ |  |
| Leave | `leave-requests/{leaveRequest}` | ✓ |  |
| Leave calendar | `leave-calendar` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Fault reports | `fault-reports/{faultReport}` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Requests | `administrative-needs/{administrativeNeed}` | ✓ |  |
| Files | `attachments/{attachment}/download` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✓ / ✓ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✓ / ✓ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Attendance | `attendance/corrections/{correction}` | ✓ |  |
| Attendance | `attendance/devices` | ✓ |  |
| Attendance | `attendance/devices/{device}` | ✓ |  |
| Attendance | `attendance/imports` | ✓ |  |
| Attendance | `attendance/unmatched-punches` | ✓ |  |
| Attendance | `attendance/quarantined-punches` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ |  |
| Store | `store/items/{item}/units` | ✓ |  |
| Store | `store/items/{item}/movements` | ✓ |  |
| Store | `item-requests` | ✓ |  |
| Store | `item-requests/{itemRequest}` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Store | `handovers/{handover}` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/termination-checks` | ✓ / ✓ / ✓ |  |
| Organization | `departments/{department}/custody` | ✓ |  |
| Custody | `custody` | ✓ |  |
| Custody | `custody/{custody}` | ✓ |  |
| Custody | `custody-returns` | ✓ |  |
| Inventory schedules | `inventory-schedules` | ✓ |  |
| Custody | `inventory-counts` | ✓ |  |
| Custody | `inventory-counts/{count}` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✓ / ✓ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `letter-templates` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Contract renewals | `contract-renewals` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Union | HR visibility applies; as a party to a complaint it still sees nothing (404) |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Settings | `PATCH settings` | ✓ | — |
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Users & roles | `PUT users/{user}/roles` | ✓ | `roles` |
| Organization | `POST departments` | ✓ | — |
| Organization | `PATCH departments/{department}` | ✓ | `update` |
| Organization | `POST departments/{department}/deactivate` | ✓ | `deactivate` |
| Organization | `POST departments/{department}/activate` | ✓ | `activate` |
| Organization | `POST job-titles` | ✓ | — |
| Organization | `PATCH job-titles/{jobTitle}` | ✓ | `update` |
| Employees | `POST employees` | ✓ | — |
| Employees | `PATCH employees/{employee}` | ✗ / ✓ / ✓ | `update` |
| Employees | `POST employees/{employee}/terminate` | ✗ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/photo` | ✓ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/contracts` | ✗ / ✓ / ✓ | — |
| Contracts | `PATCH contracts/{contract}` | ✓ | `update` |
| Documents | `POST document-types` | ✓ | — |
| Documents | `PATCH document-types/{documentType}` | ✓ | `update` |
| Employees | `POST employees/{employee}/documents` | ✓ / ✓ / ✓ | — |
| Documents | `POST documents/{document}/restore` | ✓ | — |
| Schedules & calendar | `POST schedules` | ✓ | — |
| Schedules & calendar | `PUT schedules/{schedule}` | ✓ | `update` |
| Schedules & calendar | `PATCH schedules/{schedule}` | ✓ | `update` |
| Schedules & calendar | `POST schedule-assignments` | ✓ | — |
| Schedules & calendar | `PUT schedule-assignments/{assignment}` | ✓ | `update` |
| Schedules & calendar | `PATCH schedule-assignments/{assignment}` | ✓ | `update` |
| Schedules & calendar | `POST schedule-overrides` | ✓ | — |
| Schedules & calendar | `PUT schedule-overrides/{override}` | ✓ | `update` |
| Schedules & calendar | `PATCH schedule-overrides/{override}` | ✓ | `update` |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | `approve` |
| Schedules & calendar | `POST holidays` | ✓ | — |
| Schedules & calendar | `PUT holidays/{holiday}` | ✓ | `update` |
| Schedules & calendar | `PATCH holidays/{holiday}` | ✓ | `update` |
| Approval chains | `PATCH approval-chains/{approvalChain}` | ✓ | `update` |
| Approval chains | `PUT approval-chains/{approvalChain}/steps` | ✓ | — |
| Delegations | `POST delegations` | ✓ | — |
| Delegations | `POST delegations/{delegation}/revoke` | ✓ | — |
| Leave | `POST leave-types` | ✓ | — |
| Leave | `PATCH leave-types/{leaveType}` | ✓ | `update` |
| Leave | `PUT leave-types/{leaveType}/entitlements` | ✓ | — |
| Employees | `POST employees/{employee}/leave-entitlements` | ✗ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/leave-balances/opening` | ✗ / ✓ / ✓ | — |
| Employees | `POST employees/{employee}/leave-balances/adjustments` | ✗ / ✓ / ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Leave | `POST leave-requests/{leaveRequest}/cancel` | ✓ | `cancel` |
| Leave | `POST leave-requests/{leaveRequest}/shorten` | ✓ | `shorten` |
| Leave | `POST leave-requests/{leaveRequest}/attachments` | ✓ | `attachments` |
| Fault reports | `POST fault-reports` | ✓ | — |
| Fault reports | `POST fault-reports/{faultReport}/status` | ✓ | `status` |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/punches` | ✓ | — |
| Attendance | `PATCH attendance/punches/{punch}` | ✓ | `update` |
| Attendance | `POST attendance/punches/{punch}/void` | ✓ | `void` |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Attendance | `POST attendance/devices` | ✓ | — |
| Attendance | `PATCH attendance/devices/{device}` | ✓ | `update` |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | `approve` |
| Attendance | `POST attendance/imports` | ✓ | — |
| Attendance | `POST attendance/unmatched-punches/link` | ✓ | — |
| Attendance | `POST attendance/quarantined-punches/release-batch` | ✓ | — |
| Attendance | `POST attendance/quarantined-punches/{punch}/release` | ✓ | `release` |
| Attendance | `POST attendance/quarantined-punches/{punch}/void` | ✓ | `void` |
| Store | `POST store/categories` | ✓ | — |
| Store | `PATCH store/categories/{category}` | ✓ | `update` |
| Store | `POST store/items` | ✓ | — |
| Store | `PATCH store/items/{item}` | ✓ | `update` |
| Store | `POST store/adjustments` | ✓ | — |
| Store | `POST store/write-offs` | ✓ | — |
| Store | `POST item-requests` | ✓ | — |
| Store | `POST item-requests/{itemRequest}/close` | ✓ | `close` |
| Organization | `PUT departments/{department}/custody-follower` | ✓ | — |
| Custody | `POST custody/{custody}/write-off` | ✓ | `write_off` |
| Custody | `POST custody-returns/{return}/decision` | ✓ | — |
| Inventory schedules | `POST inventory-schedules` | ✓ | — |
| Inventory schedules | `PATCH inventory-schedules/{schedule}` | ✓ | `update` |
| Custody | `POST inventory-counts/{count}/review` | ✓ | — |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Evaluations | `POST evaluation-criteria` | ✓ | — |
| Letters | `POST letter-templates` | ✓ | — |
| Letters | `POST thank-you-letters` | ✓ | — |
| Warnings | `POST warnings` | ✓ | — |
| Circulars | `POST circulars` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✓ · activate (disabled) ✓ · temporary-password ✓ |
| Account: hr account | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: system admin | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✓ (422: This step is not possible in the case's current status.) · decide (proposed) ✗ 403 · read ✓ |
| Renewal case (about an employee) | recommend (opened) ✓ · decide (recommended) ✗ 403 · read ✓ |
| Termination request (pending, of an HR member) | approve ✗ 403 · reject ✗ 403 · cancel ✗ 403 |
| Password reset request (pending, ordinary account without email) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✗ 404 · take ✗ 404 · forward ✗ 404 · raise ✗ 404 · assign ✗ 404 · close ✗ 404 · disclose ✗ 404 · read messages ✗ 404 · post message ✗ 404 · attachments ✗ 404 · access-log ✗ 404 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Union | Everything in **HR** + **Department head** |  |

#### 5. Special rules

- Everything in HR and Department head.
- As a manager it decides its team's requests; as HR it still can't decide or edit its **own** records.
- A complaint against itself or against the department it manages makes it a **party**: hidden from it even as HR (404).

---

## CEO

Role `ceo` (one active seat, DB-enforced; never with `hr`; requires an employee record). Default permissions: `employees.view_all`, `attendance.view_all`, `thank_you.draft`, `thank_you.approve`. Plus role-based rights: very confidential complaints, complaint delegations, granting protected roles, V7 account actions.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Everything an employee sees | ✔ |  | — |
| Employees (view all), attendance (view all) | ✔ | No financial fields | 200 |
| Complaints: very confidential channel, complaint delegations | ✔ | Never complaints against itself | 200 |
| Thank-you letters: draft and approve | ✔ | A letter to the CEO is approved by the Deputy | 200 |
| Warnings and contract renewals: decide cases about the Deputy CEO | ✔ | Only those cases (V18); the list is otherwise empty | 200 |
| Terminations (decide protected accounts) | ✔ | Never its own | 200 |
| Users & roles: grant protected roles; accounts of the Deputy, HR and system admins; create system-admin accounts; approve password resets | ✔ | V6 / V7 / V20b | 200 |
| Settings, audit log, organization / schedules / leave / store / attendance admin, evaluations, department reports | – | No permission | 200, 403/404 |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Users & roles | `roles` | ✓ |  |
| Users & roles | `permissions` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees` | ✓ |  |
| Employees | `employees/{employee}` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✗ / ✗ |  |
| Terminations | `termination-requests` | ✓ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✗ / ✗ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✗ / ✗ |  |
| Leave | `leave-requests` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✓ / ✓ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✓ / ✓ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Attendance | `attendance/corrections/{correction}` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ | `below_min`, `current_stock`, `min_stock` |
| Store | `item-requests` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✗ / ✗ |  |
| Custody | `inventory-counts` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✗ / ✗ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Contract renewals | `contract-renewals` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Salary (F6) | `current_salary` / contract `salary` **absent**, except on an open renewal / termination case awaiting THEIR decision (M-6, audited) |
| `termination_reason` | Visible (`employees.view_all`) |
| Restricted leave types | Masked as "Leave" (no `leave.view_all`) |
| Store item quantities | Absent |
| Normal / confidential complaints; complaints against the CEO | Invisible (404) |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Users & roles | `POST users` | ✓ | — |
| Users & roles | `PUT users/{user}/roles` | ✓ | `roles` |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | `approve` |
| Delegations | `POST delegations` | ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Fault reports | `POST fault-reports` | ✓ | — |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | `approve` |
| Store | `POST item-requests` | ✓ | — |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Complaints | `POST complaint-delegations` | ✓ | — |
| Letters | `POST thank-you-letters` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: hr account | deactivate ✓ · activate (disabled) ✓ · temporary-password ✓ |
| Account: system admin | deactivate ✓ (422: The last active system administrator cannot be deactivated.) · activate (disabled) ✓ · temporary-password ✓ |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✓ · activate (disabled) ✓ · temporary-password ✓ |
| Warning about an employee | propose (recorded) ✗ 404 · decide (proposed) ✗ 404 · read ✗ 404 |
| Renewal case (about an employee) | recommend (opened) ✗ 404 · decide (recommended) ✗ 404 · read ✗ 404 |
| Termination request (pending, of an HR member) | approve ✓ · reject ✓ · cancel ✗ 403 |
| Password reset request (pending, ordinary account without email) | approve ✓ · reject ✓ · cancel ✗ 403 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✗ 404 · take ✗ 404 · forward ✗ 404 · raise ✗ 404 · assign ✗ 404 · close ✗ 404 · disclose ✗ 404 · read messages ✗ 404 · post message ✗ 404 · attachments ✗ 404 · access-log ✗ 404 |

`POST users` (create an account without an employee record) is allowed **only for an active CEO and only as a `system_admin` account** (V20b, `UserPolicy::create`, `CreateUserAccount`): the form must offer no other role. Employee accounts are created from the employee record by HR.

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Sensitive changes | `identity.protected_roles_changed` · `sensitive_permissions_changed` · `sensitive_password_issued` · `sensitive_email_changed` · `sensitive_password_reset` · `account_deactivated / activated` | Who, which account; no secret |
| Approvals waiting | `identity.reset_request_requested` · `reset_request_approved_other_seat` · `employees.termination_requested` · `seat_backlog_*` (when a seat is filled) | Account, requester |
| Devices | `attendance_devices.registered` · `ips_changed` | Device, who changed it |
| Letters & cases | Thank-you letters to approve; `warning_proposed` / `contract_renewal.recommended` **for cases about the Deputy CEO** | Case link |
| Complaints (very confidential channel) | `complaint_needs_attention` · `complaint_handler_update` · `complaint_overdue` | Reference only |
| + everything an employee gets |  |  |

#### 5. Special rules

- **Seat cross-check (V18):** decides warnings and renewals **about the Deputy CEO**; never anything about itself. Cases about the CEO go to the Deputy.
- **Vacant seat:** if the Deputy seat is vacant, items needing the Deputy **stay pending**; they are never handed to the CEO (V20).
- Approves thank-you letters (a letter **to** the CEO is approved by the Deputy).
- Account actions (V7): the Deputy's account, HR and system admin accounts; never its own.
- Sees all employees and attendance but **not financial fields** and **not** normal/confidential complaints (404).
- Complaints against the CEO go to the Deputy and are hidden from the CEO (404).

---

## Deputy CEO

Role `deputy_ceo` (one active seat; never the CEO's person). Default permissions: `employees.view_all`, `attendance.view_all`, `warnings.decide`, `contracts.renewals.decide`, `performance.monitor`. Plus: complaints against the CEO, the monthly complaint counts, the access-log oversight, approving letters to the CEO.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Everything an employee sees | ✔ |  | — |
| Employees (view all), attendance (view all) | ✔ | No financial fields | 200 |
| Warnings and contract renewals: final decision | ✔ | Cases about the Deputy go to the CEO | 200 |
| Evaluations monitor (cycles, consistency report) | ✔ | No individual grades | 200 |
| Complaints: against the CEO; monthly counts; access-log oversight | ✔ | Never complaints against itself | 200 |
| Thank-you letters to the CEO: approve | ✔ |  | 200 |
| Terminations (decide protected accounts), password resets (approve), accounts of the CEO, HR and system admins | ✔ | V7 / V19 | 200 |
| Settings, audit log, admin screens, complaint delegations | – | No permission | 403/404 |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees` | ✓ |  |
| Employees | `employees/{employee}` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✗ / ✗ |  |
| Terminations | `termination-requests` | ✓ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✗ / ✗ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✗ / ✗ |  |
| Leave | `leave-requests` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✓ / ✓ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✓ / ✓ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Attendance | `attendance/corrections/{correction}` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ | `below_min`, `current_stock`, `min_stock` |
| Store | `item-requests` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✗ / ✗ |  |
| Custody | `inventory-counts` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Complaints | `complaints/stats/monthly` | ✓ |  |
| Complaint access logs | `complaint-access-logs` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✗ / ✗ |  |
| Evaluations | `performance/consistency` | ✓ |  |
| Department reports | `department-reports` | ✓ |  |
| Evaluations | `performance/cycles` | ✓ |  |
| Evaluations | `performance/cycles/{cycle}` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Contract renewals | `contract-renewals` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Salary (F6) | `current_salary` / contract `salary` **absent**, except on an open renewal / termination case awaiting THEIR decision (M-6, audited) |
| `termination_reason` | Visible (`employees.view_all`) |
| Restricted leave types | Masked as "Leave" |
| Store item quantities | Absent |
| Access-log oversight | Complainant, disclosed people, accused, level, channel, number and id hidden; an opaque reference; handlers shown as "assigned handler" |
| Complaints against the Deputy | Invisible (404) |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | `approve` |
| Delegations | `POST delegations` | ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Fault reports | `POST fault-reports` | ✓ | — |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | `approve` |
| Store | `POST item-requests` | ✓ | — |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: hr account | deactivate ✓ · activate (disabled) ✓ · temporary-password ✓ |
| Account: system admin | deactivate ✓ (422: The last active system administrator cannot be deactivated.) · activate (disabled) ✓ · temporary-password ✓ |
| Account: ceo | deactivate ✓ · activate (disabled) ✓ · temporary-password ✓ |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✗ 403 · decide (proposed) ✓ (422: There is no active letter template for this kind. Ask HR) · read ✓ |
| Renewal case (about an employee) | recommend (opened) ✗ 403 · decide (recommended) ✓ · read ✓ |
| Termination request (pending, of an HR member) | approve ✓ · reject ✓ · cancel ✗ 403 |
| Password reset request (pending, ordinary account without email) | approve ✓ · reject ✓ · cancel ✗ 403 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✗ 404 · take ✗ 404 · forward ✗ 404 · raise ✗ 404 · assign ✗ 404 · close ✗ 404 · disclose ✗ 404 · read messages ✗ 404 · post message ✗ 404 · attachments ✗ 404 · access-log ✗ 404 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Sensitive changes | Same identity set as the CEO | Who, which account |
| Decisions | `warning_proposed` · `contract_renewal.recommended` · `remind_administration` · `inform_overdue` · `seat_waiting` | Case link |
| Complaints | `complaint_unhandled` (a complaint nobody in HR may handle; content-free) + handler notifications for complaints against the CEO | Reference only |
| Devices | `attendance_devices.registered` · `ips_changed` |  |
| + everything an employee gets |  |  |

#### 5. Special rules

- **Final decider** for warnings and renewals (V3), and for cases **about the CEO** (V18, documented conflict of interest; owner confirms later).
- Never decides about itself; cases about the Deputy go to the CEO. Vacant CEO seat → those wait.
- Oversight (V15/V16/V23): sees access-log **metadata** of all complaints under an opaque reference, with complainant, accused, level and channel hidden; never content.
- Monthly complaint counts: numbers only, excluding complaints where it is a party.
- A complaint against the Deputy goes to the CEO and is invisible to the Deputy (404).

---

## System admin

Role `system_admin` (technical). Usually **no employee record** (`employee: null`): hide every "my …" screen. Default permissions: `roles.manage`, `settings.manage`, `audit.view`.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Settings | ✔ |  | 200 |
| Audit log (values hidden) | ✔ | V11 | 200 |
| Users & roles: ordinary permissions of roles | ✔ | Never sensitive permissions or its own role | 200 |
| Notifications, my account (password, language) | ✔ |  | 200 |
| Organization (view) | – | Readable, but nothing to manage: use only in pickers | 200 |
| Every "my …" screen (profile, attendance, leave, requests, custody, evaluations, letters), store, complaints, approvals, circulars, memos, issues, fault reports | – | No employee record (`employee: null`): the lists answer empty; hide them | 200 |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Settings | `settings` | ✓ |  |
| Audit log | `audit-logs` | ✓ |  |
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Users & roles | `users` | ✓ |  |
| Users & roles | `users/{user}` | ✓ |  |
| Users & roles | `roles` | ✓ |  |
| Users & roles | `permissions` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Documents | `document-types` | ✓ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Leave | `leave-requests` | ✓ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ | `below_min`, `current_stock`, `min_stock` |
| Store | `handovers` | ✓ |  |
| Custody | `inventory-counts` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Audit log values | `[hidden]` for personal, free-text and financial fields (V11) |
| Everything employee-related | Not readable (403/404) |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Settings | `PATCH settings` | ✓ | — |
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Users & roles | `PUT users/{user}/roles` | ✓ | `roles` |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: hr account | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: system admin | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✗ 404 · decide (proposed) ✗ 404 · read ✗ 404 |
| Renewal case (about an employee) | recommend (opened) ✗ 404 · decide (recommended) ✗ 404 · read ✗ 404 |
| Termination request (pending, of an HR member) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Password reset request (pending, ordinary account without email) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✗ 404 · take ✗ 404 · forward ✗ 404 · raise ✗ 404 · assign ✗ 404 · close ✗ 404 · disclose ✗ 404 · read messages ✗ 404 · post message ✗ 404 · attachments ✗ 404 · access-log ✗ 404 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Own account | `identity.temporary_password_issued` |  |
| Otherwise | Nothing by default (sensitive-change notices go to the CEO and the Deputy) |  |

#### 5. Special rules

- Edits **ordinary** permissions only; sensitive permissions and its own role are the CEO's (V8); can't edit the permissions of a role it holds.
- Audit log: sees who / what / when / which fields, **values hidden** for personal, free-text and financial fields (V11).
- Can't combine with hr, ceo or deputy_ceo. Can't register attendance devices (HR only, G-05).
- Accounts without an employee record get empty lists, never a server error (a sweep test checks every list route for every account type).

---

## Storekeeper

Role `storekeeper` (optional; granted by HR or the CEO). Default permissions: `store.manage_catalog`, `store.receive_stock`, `store.handover`, `store.view_all`, `custody.view_all`, `custody.manage`.

#### 1. Menu (by what this account uses)

| Section | Show | Why | Probe: list answers |
|---|---|---|---|
| Everything an employee sees | ✔ |  | — |
| Store: catalog (with quantities), receipts, approved requests ready to hand over, handovers | ✔ | Never to itself | 200 |
| Custody: records, returns, department custody | ✔ |  | 200 |
| Stock adjustments, write-offs, inventory schedules | – | HR only | 403/404 |
| Users & roles, settings, audit log, admin screens | – | No permission | 200, 403/404 |

A list that answers 200 is often just **empty** for this account (lists are scoped to the viewer): the probe column is not a reason to show a section.

#### 2. Screens (GET it may call)

For `employees/{employee}/…`, the cell is **self / own team / other employee** (✓ allowed, ✗ refused).

| Section | Endpoint | Allowed | Fields hidden for this role (vs other roles) |
|---|---|---|---|
| Account | `auth/me` | ✓ |  |
| Users & roles | `password-reset-requests` | ✓ |  |
| Organization | `departments` | ✓ |  |
| Organization | `departments/tree` | ✓ |  |
| Organization | `departments/{department}` | ✓ |  |
| Organization | `job-titles` | ✓ |  |
| Account | `me/profile` | ✓ |  |
| Employees | `employees/{employee}` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/job-history` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/contracts` | ✓ / ✗ / ✗ |  |
| Documents | `document-types` | ✓ |  |
| Employees | `employees/{employee}/documents` | ✓ / ✗ / ✗ |  |
| Schedules & calendar | `holidays` | ✓ |  |
| Approvals inbox | `approvals/inbox` | ✓ |  |
| Approvals inbox | `approvals/decisions` | ✓ |  |
| Delegations | `delegations` | ✓ |  |
| Leave | `leave-types` | ✓ |  |
| Leave | `leave-types/{leaveType}/entitlements` | ✓ |  |
| Employees | `employees/{employee}/leave-types/available` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-entitlements` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/leave-balances/history` | ✓ / ✗ / ✗ |  |
| Leave | `leave-requests` | ✓ |  |
| Fault reports | `fault-reports` | ✓ |  |
| Requests | `administrative-needs` | ✓ |  |
| Employees | `employees/{employee}/request-history` | ✓ / ✓ / ✓ |  |
| Notifications | `notifications` | ✓ |  |
| Notifications | `notifications/unread-count` | ✓ |  |
| Notifications | `push/vapid-public-key` | ✓ |  |
| Employees | `employees/{employee}/attendance` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/attendance/punches` | ✓ / ✗ / ✗ |  |
| Employees | `employees/{employee}/attendance/monthly` | ✓ / ✗ / ✗ |  |
| Attendance | `attendance/corrections` | ✓ |  |
| Store | `store/categories` | ✓ |  |
| Store | `store/items` | ✓ |  |
| Store | `store/items/{item}` | ✓ |  |
| Store | `store/items/{item}/units` | ✓ |  |
| Store | `store/items/{item}/movements` | ✓ |  |
| Store | `item-requests` | ✓ |  |
| Store | `item-requests/{itemRequest}` | ✓ |  |
| Store | `handovers` | ✓ |  |
| Store | `handovers/{handover}` | ✓ |  |
| Employees | `employees/{employee}/custody` | ✓ / ✓ / ✓ |  |
| Employees | `employees/{employee}/termination-checks` | ✓ / ✓ / ✓ |  |
| Organization | `departments/{department}/custody` | ✓ |  |
| Custody | `custody` | ✓ |  |
| Custody | `custody/{custody}` | ✓ |  |
| Custody | `custody-returns` | ✓ |  |
| Custody | `inventory-counts` | ✓ |  |
| Custody | `inventory-counts/{count}` | ✓ |  |
| Complaints | `complaints` | ✓ |  |
| Complaints | `complaints/accused-options` | ✓ |  |
| Complaints | `complaint-delegations` | ✓ |  |
| Complaints | `complaints/dashboard` | ✓ |  |
| Evaluations | `evaluation-criteria` | ✓ |  |
| Evaluations | `evaluations` | ✓ |  |
| Employees | `employees/{employee}/evaluations/summary` | ✓ / ✗ / ✗ |  |
| Department reports | `department-reports` | ✓ |  |
| Letters | `thank-you-letters` | ✓ |  |
| Warnings | `warnings` | ✓ |  |
| Circulars | `circulars` | ✓ |  |
| Memos | `memos` | ✓ |  |
| Issues | `issues` | ✓ |  |

#### 2b. Hidden or masked fields (from the resource code)

| Data | For this account |
|---|---|
| Store item quantities | Visible (`store.view_all`) |
| Restricted leave types | Masked as "Leave" for others |

#### 3. Actions

The `abilities` column names the flag on the record that controls the button (F3, Phase 10); "—" = no record yet (a create) or no flag. ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | — |
| Account | `POST auth/logout` | ✓ | — |
| Account | `POST auth/forgot-password` | ✓ | — |
| Account | `POST auth/reset-password` | ✓ | — |
| Account | `POST auth/confirm-email` | ✓ | — |
| Account | `POST auth/logout-all` | ✓ | — |
| Account | `PATCH auth/me/locale` | ✓ | — |
| Account | `POST auth/change-password` | ✓ | — |
| Delegations | `POST delegations` | ✓ | — |
| Leave | `POST leave-requests` | ✓ | — |
| Fault reports | `POST fault-reports` | ✓ | — |
| Requests | `POST administrative-needs` | ✓ | — |
| Notifications | `POST notifications/read-all` | ✓ | — |
| Notifications | `POST push-subscriptions` | ✓ | — |
| Notifications | `DELETE push-subscriptions` | ✓ | — |
| Attendance | `POST attendance/corrections` | ✓ | — |
| Store | `POST store/categories` | ✓ | — |
| Store | `PATCH store/categories/{category}` | ✓ | `update` |
| Store | `POST store/items` | ✓ | — |
| Store | `PATCH store/items/{item}` | ✓ | `update` |
| Store | `POST store/receipts` | ✓ | — |
| Store | `POST item-requests` | ✓ | — |
| Store | `POST item-requests/{itemRequest}/handovers` | ✓ | `handovers` |
| Store | `POST handovers` | ✓ | — |
| Store | `POST handovers/{handover}/attachments` | ✓ | `attachments` |
| Custody | `POST custody/{custody}/return` | ✓ | `return` |
| Custody | `POST custody/{custody}/transfer` | ✓ | `transfer` |
| Complaints | `POST complaints` | ✓ | — |
| Complaints | `POST complaints/level-preview` | ✓ | — |
| Memos | `POST memos` | ✓ | — |

#### 3b. Per-record actions, probed on real records

Each action was tried on a record in the right state and on each target account. The probe employee (in the IT team, managed by the probe department head) is the **subject** of the warning and of the renewal case and the **complainant** of the complaint. ✓ allowed (a 422 is a business rule of that record, noted) · ✗ refused (403, or 404 = hidden).

| Record / target | Actions |
|---|---|
| Account: ordinary | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: hr account | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: system admin | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Account: deputy_ceo | deactivate ✗ 403 · activate (disabled) ✗ 403 · temporary-password ✗ 403 |
| Warning about an employee | propose (recorded) ✗ 404 · decide (proposed) ✗ 404 · read ✗ 404 |
| Renewal case (about an employee) | recommend (opened) ✗ 404 · decide (recommended) ✗ 404 · read ✗ 404 |
| Termination request (pending, of an HR member) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Password reset request (pending, ordinary account without email) | approve ✗ 404 · reject ✗ 404 · cancel ✗ 404 |
| Complaint (filed by an IT employee against an IT colleague (manager channel)) | read ✗ 404 · take ✗ 404 · forward ✗ 404 · raise ✗ 404 · assign ✗ 404 · close ✗ 404 · disclose ✗ 404 · read messages ✗ 404 · post message ✗ 404 · attachments ✗ 404 · access-log ✗ 404 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Store | `store.ready_for_handover` · `store.stock_below_minimum` · `custody.terminated_with_custody` | Request / item / employee |
| + everything an employee gets |  |  |

#### 5. Special rules

- Receives stock, hands over approved item requests and records custody; **never to itself** (handover to oneself: 422).
- HR hands over only when **no storekeeper is active** (H-11).
- Stock adjustments and write-offs are HR's.

---

## Common

### Auth flow

| Step | Endpoint | Notes |
|---|---|---|
| Log in | `POST auth/login` `{login, password}` | `login` = email or employee number. Body `{data: {token, expires_in: 900, user}}` + HttpOnly refresh cookie `hr_refresh_token` (Path `/api/v1/auth`, SameSite=Strict, 30 days). Keep the token **in memory only**. 5 failures per account and IP, or 30 per IP, per minute → 429. |
| Session | `GET auth/me` | Roles, permissions, `employee` (null for no record), `managed_department_ids`, `must_change_password`, `security_notice` (after an approved no-email reset). Drive the menu from it. |
| Refresh | `POST auth/refresh` (no Bearer, credentials included) | Rotates the cookie; one refresh in flight; 401 → login. Production: frontend and API on the **same site**. |
| Forced change | any call while `must_change_password` | `403 {code: "password_change_required"}`; only `auth/me`, `change-password`, `logout(-all)`, `refresh` work. |
| Disabled | any call | `403 {code: "account_disabled"}` → log out. |
| Email change | `POST auth/confirm-email {token}` | The page behind the emailed link (`/auth/confirm-email?token=`). |

### Errors

| Status | Meaning | UI |
|---|---|---|
| 401 | Token expired | Refresh once, retry |
| 403 | You may see the area but not do this | Toast; hide the button next time |
| 404 | Not found **or not visible to you** (always for complaints, evaluations, year summaries, request history, access logs) | "Not found", never "forbidden" |
| 422 | `{message, errors: {field: [...]}}`; business rules use pseudo-fields (`balance`, `status`, `roles`, …) | Show next to fields / as an alert |
| 202 | **Pending a second person** (resets without email, first email, past schedule overrides, protected terminations) | "Waiting for approval" |
| 429 | Throttled | Retry later |

### Pagination

`?page=&per_page=` (default 15, max 100), Laravel shape `{data, links, meta}`. Cursor pagination:
`employees/{id}/request-history`. Not paginated: `departments/tree`, `calendar/working-days`, attendance ranges (93 days max), `leave-calendar`, `evaluation-criteria`.

### Security audit changes

See `CHANGELOG.md`, "2026-11-21: Security review fixes" (full table).

### Phase 10 (built, 2026-11-22) and what comes next

| # | Status |
|---|---|
| F2 | **Built:** `GET requests/feed` (see FRONTEND_GUIDE §3.5b) |
| F3 | **Built:** `abilities` on every record (table above) |
| F4 | **Built:** `GET attendance/department?from=&to=` |
| F5 | **Built:** `GET contracts` (HR) |
| F6 | **Built:** salary on the contract; `current_salary` for the employee and HR only (+ the M-6 decider exception) |
| Exports | **Built:** `exports/catalog`, `exports`, 13 lists + 9 reports (FRONTEND_GUIDE §3.17) |
| F1 | Dashboard: Phase 11 (group 2) |

Full list of changes: `../CHANGELOG.md` (2026-11-22: Phase 10).
---

## Report

### Routes the probe couldn't exercise (need a real record)

Access is per record (the record's policy / visibility service); see the matching module in `FRONTEND_GUIDE.md`:

`POST password-reset-requests/{passwordResetRequest}/approve`, `POST password-reset-requests/{passwordResetRequest}/reject`, `POST password-reset-requests/{passwordResetRequest}/cancel`, `PUT roles/{role}/permissions`, `POST termination-requests/{terminationRequest}/approve`, `POST termination-requests/{terminationRequest}/reject`, `POST termination-requests/{terminationRequest}/cancel`, `GET files/contracts/{contract}`, `GET documents/{document}/file`, `POST approval-steps/{approvalStep}/approve`, `POST approval-steps/{approvalStep}/reject`, `GET attachments/{attachment}/file`, `POST notifications/{notification}/read`, `GET attendance/imports/{batch}`, `GET complaints/{complaint}`, `POST complaints/{complaint}/raise`, `POST complaints/{complaint}/forward`, `POST complaints/{complaint}/take`, `POST complaints/{complaint}/assign`, `POST complaints/{complaint}/close`, `POST complaints/{complaint}/disclose`, `POST complaint-delegations/{delegation}/revoke`, `GET complaints/{complaint}/messages`, `POST complaints/{complaint}/messages`, `GET complaints/{complaint}/attachments`, `POST complaints/{complaint}/attachments`, `GET complaints/{complaint}/attachments/{attachment}/download`, `GET complaints/{complaint}/access-log`, `GET complaint-attachments/{attachment}/file`, `PATCH evaluation-criteria/{criterion}`, `GET evaluations/{evaluation}`, `PUT evaluations/{evaluation}/scores`, `POST evaluations/{evaluation}/submit`, `POST evaluations/{evaluation}/exclude`, `POST evaluations/{evaluation}/reopen`, `POST evaluations/{evaluation}/reassign`, `POST evaluations/{evaluation}/acknowledge`, `POST evaluations/{evaluation}/comment`, `POST evaluations/{evaluation}/hr-response`, `GET department-reports/{report}`, `PATCH department-reports/{report}`, `POST department-reports/{report}/refresh`, `POST department-reports/{report}/submit`, `PATCH letter-templates/{template}`, `GET thank-you-letters/{letter}`, `PATCH thank-you-letters/{letter}`, `POST thank-you-letters/{letter}/cancel`, `POST thank-you-letters/{letter}/approve`, `POST thank-you-letters/{letter}/acknowledge`, `GET thank-you-letters/{letter}/pdf-link`, `POST thank-you-letters/{letter}/signed-copy`, `GET letters/{type}/{id}/pdf`, `GET warnings/{warning}`, `POST warnings/{warning}/record`, `POST warnings/{warning}/dismiss`, `POST warnings/{warning}/respond`, `POST warnings/{warning}/propose`, `POST warnings/{warning}/decide`, `POST warnings/{warning}/inform`, `GET warnings/{warning}/pdf-link`, `POST warnings/{warning}/signed-copy`, `GET contract-renewals/{renewal}`, `POST contract-renewals/{renewal}/recommend`, `POST contract-renewals/{renewal}/decide`, `POST contract-renewals/{renewal}/inform`, `GET circulars/{circular}`, `POST circulars/{circular}/acknowledge`, `POST circulars/{circular}/withdraw`, `GET circulars/{circular}/recipients`, `GET memos/{memo}`, `POST memos/{memo}/withdraw`, `GET issues/{issue}`, `POST issues/{issue}/status`

