# Frontend handoff: what each account type sees and does

**For:** the hr-front developer. **Generated from the code on 2026-11-21** (commit after `4c5d150`), not from memory:
- **Allowed / refused** cells come from a probe that called every `/api/v1` route as each account type against a test
  database (empty body for writes: authorization runs before validation, so 403 vs 422 is the real access answer).
- **Hidden fields** compare the JSON each account receives for the same record.
- **Permissions** come from `src/Modules/Identity/Enums/Role.php`; notifications from `lang/en/*.php` and their senders.

Read with: `docs/FRONTEND_GUIDE.md` (per module: flows, button rules, statuses), `docs/FRONTEND_SECURITY_CHANGES.md`,
`docs/openapi.json` (every field). **`abilities` flags don't exist yet** (Phase 10, F3): every action row says
"pending Phase 10"; until then, show buttons from `permissions[]`, the rules below, and the API's answer.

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


---

## Employee

Every account linked to an employee record has the `employee` role. No permissions; self-service only.

#### 1. Menu

| Show | Hide |
|---|---|
| Account, Users & roles, Organization, Documents, Schedules & calendar, Approvals inbox, Delegations, Leave, Fault reports, Requests, Notifications, Attendance, Store, Custody, Complaints, Evaluations, Department reports, Letters, Warnings, Circulars, Memos, Issues | Settings, Audit log, Terminations, Contracts, Approval chains, Leave calendar, Files, Inventory schedules, Complaint access logs, Contract renewals |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

#### 1. Menu

| Show | Hide |
|---|---|
| Account, Users & roles, Organization, Documents, Schedules & calendar, Approvals inbox, Delegations, Leave, Leave calendar, Fault reports, Requests, Notifications, Attendance, Store, Custody, Complaints, Evaluations, Department reports, Letters, Warnings, Circulars, Memos, Issues | Settings, Audit log, Terminations, Contracts, Approval chains, Files, Inventory schedules, Complaint access logs, Contract renewals |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

#### 1. Menu

| Show | Hide |
|---|---|
| Settings, Audit log, Account, Users & roles, Organization, Terminations, Documents, Schedules & calendar, Approvals inbox, Approval chains, Delegations, Leave, Leave calendar, Fault reports, Requests, Files, Notifications, Attendance, Store, Custody, Inventory schedules, Complaints, Evaluations, Department reports, Letters, Warnings, Contract renewals, Circulars, Memos, Issues | Contracts, Complaint access logs |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Settings | `PATCH settings` | ✓ | pending Phase 10 |
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Users & roles | `PUT users/{user}/roles` | ✓ | pending Phase 10 |
| Organization | `POST departments` | ✓ | pending Phase 10 |
| Organization | `PATCH departments/{department}` | ✓ | pending Phase 10 |
| Organization | `POST departments/{department}/deactivate` | ✓ | pending Phase 10 |
| Organization | `POST departments/{department}/activate` | ✓ | pending Phase 10 |
| Organization | `POST job-titles` | ✓ | pending Phase 10 |
| Organization | `PATCH job-titles/{jobTitle}` | ✓ | pending Phase 10 |
| Employees | `POST employees` | ✓ | pending Phase 10 |
| Employees | `PATCH employees/{employee}` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/terminate` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/photo` | ✓ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/contracts` | ✗ / ✓ / ✓ | pending Phase 10 |
| Contracts | `PATCH contracts/{contract}` | ✓ | pending Phase 10 |
| Documents | `POST document-types` | ✓ | pending Phase 10 |
| Documents | `PATCH document-types/{documentType}` | ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/documents` | ✓ / ✓ / ✓ | pending Phase 10 |
| Documents | `POST documents/{document}/restore` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedules` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT schedules/{schedule}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH schedules/{schedule}` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-assignments` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT schedule-assignments/{assignment}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH schedule-assignments/{assignment}` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-overrides` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT schedule-overrides/{override}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH schedule-overrides/{override}` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST holidays` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT holidays/{holiday}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH holidays/{holiday}` | ✓ | pending Phase 10 |
| Approval chains | `PATCH approval-chains/{approvalChain}` | ✓ | pending Phase 10 |
| Approval chains | `PUT approval-chains/{approvalChain}/steps` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Delegations | `POST delegations/{delegation}/revoke` | ✓ | pending Phase 10 |
| Leave | `POST leave-types` | ✓ | pending Phase 10 |
| Leave | `PATCH leave-types/{leaveType}` | ✓ | pending Phase 10 |
| Leave | `PUT leave-types/{leaveType}/entitlements` | ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/leave-entitlements` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/leave-balances/opening` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/leave-balances/adjustments` | ✗ / ✓ / ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests/{leaveRequest}/cancel` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests/{leaveRequest}/shorten` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests/{leaveRequest}/attachments` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports/{faultReport}/status` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/punches` | ✓ | pending Phase 10 |
| Attendance | `PATCH attendance/punches/{punch}` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/punches/{punch}/void` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/devices` | ✓ | pending Phase 10 |
| Attendance | `PATCH attendance/devices/{device}` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/imports` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/unmatched-punches/link` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/quarantined-punches/release-batch` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/quarantined-punches/{punch}/release` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/quarantined-punches/{punch}/void` | ✓ | pending Phase 10 |
| Store | `POST store/categories` | ✓ | pending Phase 10 |
| Store | `PATCH store/categories/{category}` | ✓ | pending Phase 10 |
| Store | `POST store/items` | ✓ | pending Phase 10 |
| Store | `PATCH store/items/{item}` | ✓ | pending Phase 10 |
| Store | `POST store/adjustments` | ✓ | pending Phase 10 |
| Store | `POST store/write-offs` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Store | `POST item-requests/{itemRequest}/close` | ✓ | pending Phase 10 |
| Organization | `PUT departments/{department}/custody-follower` | ✓ | pending Phase 10 |
| Custody | `POST custody/{custody}/write-off` | ✓ | pending Phase 10 |
| Custody | `POST custody-returns/{return}/decision` | ✓ | pending Phase 10 |
| Inventory schedules | `POST inventory-schedules` | ✓ | pending Phase 10 |
| Inventory schedules | `PATCH inventory-schedules/{schedule}` | ✓ | pending Phase 10 |
| Custody | `POST inventory-counts/{count}/review` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Evaluations | `POST evaluation-criteria` | ✓ | pending Phase 10 |
| Letters | `POST letter-templates` | ✓ | pending Phase 10 |
| Letters | `POST thank-you-letters` | ✓ | pending Phase 10 |
| Warnings | `POST warnings` | ✓ | pending Phase 10 |
| Circulars | `POST circulars` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

#### 1. Menu

| Show | Hide |
|---|---|
| Settings, Audit log, Account, Users & roles, Organization, Terminations, Documents, Schedules & calendar, Approvals inbox, Approval chains, Delegations, Leave, Leave calendar, Fault reports, Requests, Files, Notifications, Attendance, Store, Custody, Inventory schedules, Complaints, Evaluations, Department reports, Letters, Warnings, Contract renewals, Circulars, Memos, Issues | Contracts, Complaint access logs |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Settings | `PATCH settings` | ✓ | pending Phase 10 |
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Users & roles | `PUT users/{user}/roles` | ✓ | pending Phase 10 |
| Organization | `POST departments` | ✓ | pending Phase 10 |
| Organization | `PATCH departments/{department}` | ✓ | pending Phase 10 |
| Organization | `POST departments/{department}/deactivate` | ✓ | pending Phase 10 |
| Organization | `POST departments/{department}/activate` | ✓ | pending Phase 10 |
| Organization | `POST job-titles` | ✓ | pending Phase 10 |
| Organization | `PATCH job-titles/{jobTitle}` | ✓ | pending Phase 10 |
| Employees | `POST employees` | ✓ | pending Phase 10 |
| Employees | `PATCH employees/{employee}` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/terminate` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/photo` | ✓ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/contracts` | ✗ / ✓ / ✓ | pending Phase 10 |
| Contracts | `PATCH contracts/{contract}` | ✓ | pending Phase 10 |
| Documents | `POST document-types` | ✓ | pending Phase 10 |
| Documents | `PATCH document-types/{documentType}` | ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/documents` | ✓ / ✓ / ✓ | pending Phase 10 |
| Documents | `POST documents/{document}/restore` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedules` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT schedules/{schedule}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH schedules/{schedule}` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-assignments` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT schedule-assignments/{assignment}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH schedule-assignments/{assignment}` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-overrides` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT schedule-overrides/{override}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH schedule-overrides/{override}` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST holidays` | ✓ | pending Phase 10 |
| Schedules & calendar | `PUT holidays/{holiday}` | ✓ | pending Phase 10 |
| Schedules & calendar | `PATCH holidays/{holiday}` | ✓ | pending Phase 10 |
| Approval chains | `PATCH approval-chains/{approvalChain}` | ✓ | pending Phase 10 |
| Approval chains | `PUT approval-chains/{approvalChain}/steps` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Delegations | `POST delegations/{delegation}/revoke` | ✓ | pending Phase 10 |
| Leave | `POST leave-types` | ✓ | pending Phase 10 |
| Leave | `PATCH leave-types/{leaveType}` | ✓ | pending Phase 10 |
| Leave | `PUT leave-types/{leaveType}/entitlements` | ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/leave-entitlements` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/leave-balances/opening` | ✗ / ✓ / ✓ | pending Phase 10 |
| Employees | `POST employees/{employee}/leave-balances/adjustments` | ✗ / ✓ / ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests/{leaveRequest}/cancel` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests/{leaveRequest}/shorten` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests/{leaveRequest}/attachments` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports/{faultReport}/status` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/punches` | ✓ | pending Phase 10 |
| Attendance | `PATCH attendance/punches/{punch}` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/punches/{punch}/void` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/devices` | ✓ | pending Phase 10 |
| Attendance | `PATCH attendance/devices/{device}` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/imports` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/unmatched-punches/link` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/quarantined-punches/release-batch` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/quarantined-punches/{punch}/release` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/quarantined-punches/{punch}/void` | ✓ | pending Phase 10 |
| Store | `POST store/categories` | ✓ | pending Phase 10 |
| Store | `PATCH store/categories/{category}` | ✓ | pending Phase 10 |
| Store | `POST store/items` | ✓ | pending Phase 10 |
| Store | `PATCH store/items/{item}` | ✓ | pending Phase 10 |
| Store | `POST store/adjustments` | ✓ | pending Phase 10 |
| Store | `POST store/write-offs` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Store | `POST item-requests/{itemRequest}/close` | ✓ | pending Phase 10 |
| Organization | `PUT departments/{department}/custody-follower` | ✓ | pending Phase 10 |
| Custody | `POST custody/{custody}/write-off` | ✓ | pending Phase 10 |
| Custody | `POST custody-returns/{return}/decision` | ✓ | pending Phase 10 |
| Inventory schedules | `POST inventory-schedules` | ✓ | pending Phase 10 |
| Inventory schedules | `PATCH inventory-schedules/{schedule}` | ✓ | pending Phase 10 |
| Custody | `POST inventory-counts/{count}/review` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Evaluations | `POST evaluation-criteria` | ✓ | pending Phase 10 |
| Letters | `POST letter-templates` | ✓ | pending Phase 10 |
| Letters | `POST thank-you-letters` | ✓ | pending Phase 10 |
| Warnings | `POST warnings` | ✓ | pending Phase 10 |
| Circulars | `POST circulars` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

#### 1. Menu

| Show | Hide |
|---|---|
| Account, Users & roles, Organization, Terminations, Documents, Schedules & calendar, Approvals inbox, Delegations, Leave, Fault reports, Requests, Notifications, Attendance, Store, Custody, Complaints, Evaluations, Department reports, Letters, Warnings, Contract renewals, Circulars, Memos, Issues | Settings, Audit log, Contracts, Approval chains, Leave calendar, Files, Inventory schedules, Complaint access logs |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Users & roles | `POST users` | ✓ | pending Phase 10 |
| Users & roles | `PUT users/{user}/roles` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Complaints | `POST complaint-delegations` | ✓ | pending Phase 10 |
| Letters | `POST thank-you-letters` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

#### 1. Menu

| Show | Hide |
|---|---|
| Account, Users & roles, Organization, Terminations, Documents, Schedules & calendar, Approvals inbox, Delegations, Leave, Fault reports, Requests, Notifications, Attendance, Store, Custody, Complaints, Complaint access logs, Evaluations, Department reports, Letters, Warnings, Contract renewals, Circulars, Memos, Issues | Settings, Audit log, Contracts, Approval chains, Leave calendar, Files, Inventory schedules |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Schedules & calendar | `POST schedule-overrides/{override}/approve` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/devices/{device}/approve` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

#### 1. Menu

| Show | Hide |
|---|---|
| Settings, Audit log, Account, Users & roles, Organization, Documents, Schedules & calendar, Approvals inbox, Delegations, Leave, Notifications, Store, Custody, Complaints, Evaluations, Department reports, Letters, Warnings, Circulars, Memos, Issues | Terminations, Contracts, Approval chains, Leave calendar, Fault reports, Requests, Files, Attendance, Inventory schedules, Complaint access logs, Contract renewals |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Settings | `PATCH settings` | ✓ | pending Phase 10 |
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Users & roles | `POST users/{user}/temporary-password` | ✓ | pending Phase 10 |
| Users & roles | `PUT users/{user}/roles` | ✓ | pending Phase 10 |
| Users & roles | `POST users/{user}/deactivate` | ✓ | pending Phase 10 |
| Users & roles | `POST users/{user}/activate` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |

#### 4. Notifications (in-app always; email when the account has an address; Web Push when subscribed)

| Area | Kinds | Content |
|---|---|---|
| Own account | `identity.temporary_password_issued` |  |
| Otherwise | Nothing by default (sensitive-change notices go to the CEO and the Deputy) |  |

#### 5. Special rules

- Edits **ordinary** permissions only; sensitive permissions and its own role are the CEO's (V8); can't edit the permissions of a role it holds.
- Audit log: sees who / what / when / which fields, **values hidden** for personal, free-text and financial fields (V11).
- Can't combine with hr, ceo or deputy_ceo. Can't register attendance devices (HR only, G-05).
- Known bug: `GET item-requests` answers **500** for an account without an employee record (see the report at the end).

---

## Storekeeper

Role `storekeeper` (optional; granted by HR or the CEO). Default permissions: `store.manage_catalog`, `store.receive_stock`, `store.handover`, `store.view_all`, `custody.view_all`, `custody.manage`.

#### 1. Menu

| Show | Hide |
|---|---|
| Account, Users & roles, Organization, Documents, Schedules & calendar, Approvals inbox, Delegations, Leave, Fault reports, Requests, Notifications, Attendance, Store, Custody, Complaints, Evaluations, Department reports, Letters, Warnings, Circulars, Memos, Issues | Settings, Audit log, Terminations, Contracts, Approval chains, Leave calendar, Files, Inventory schedules, Complaint access logs, Contract renewals |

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

#### 3. Actions

The `abilities` flag column is **pending Phase 10** for every row (F3: not built yet). ✓* = passes the role check; the per-record check runs after validation (the button may still be refused for a given record).

| Section | Endpoint | Allowed | `abilities` flag |
|---|---|---|---|
| Account | `POST auth/login` | ✓ | pending Phase 10 |
| Account | `POST auth/logout` | ✓ | pending Phase 10 |
| Account | `POST auth/forgot-password` | ✓ | pending Phase 10 |
| Account | `POST auth/reset-password` | ✓ | pending Phase 10 |
| Account | `POST auth/confirm-email` | ✓ | pending Phase 10 |
| Account | `POST auth/logout-all` | ✓ | pending Phase 10 |
| Account | `PATCH auth/me/locale` | ✓ | pending Phase 10 |
| Account | `POST auth/change-password` | ✓ | pending Phase 10 |
| Delegations | `POST delegations` | ✓ | pending Phase 10 |
| Leave | `POST leave-requests` | ✓ | pending Phase 10 |
| Fault reports | `POST fault-reports` | ✓ | pending Phase 10 |
| Requests | `POST administrative-needs` | ✓ | pending Phase 10 |
| Notifications | `POST notifications/read-all` | ✓ | pending Phase 10 |
| Notifications | `POST push-subscriptions` | ✓ | pending Phase 10 |
| Notifications | `DELETE push-subscriptions` | ✓ | pending Phase 10 |
| Attendance | `POST attendance/corrections` | ✓ | pending Phase 10 |
| Store | `POST store/categories` | ✓ | pending Phase 10 |
| Store | `PATCH store/categories/{category}` | ✓ | pending Phase 10 |
| Store | `POST store/items` | ✓ | pending Phase 10 |
| Store | `PATCH store/items/{item}` | ✓ | pending Phase 10 |
| Store | `POST store/receipts` | ✓ | pending Phase 10 |
| Store | `POST item-requests` | ✓ | pending Phase 10 |
| Store | `POST item-requests/{itemRequest}/handovers` | ✓ | pending Phase 10 |
| Store | `POST handovers` | ✓ | pending Phase 10 |
| Store | `POST handovers/{handover}/attachments` | ✓ | pending Phase 10 |
| Custody | `POST custody/{custody}/return` | ✓ | pending Phase 10 |
| Custody | `POST custody/{custody}/transfer` | ✓ | pending Phase 10 |
| Complaints | `POST complaints` | ✓ | pending Phase 10 |
| Complaints | `POST complaints/level-preview` | ✓ | pending Phase 10 |
| Memos | `POST memos` | ✓ | pending Phase 10 |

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

See `docs/FRONTEND_SECURITY_CHANGES.md` (full table and UI to-dos).

### Coming in Phase 10 (planned, not built)

| # | What |
|---|---|
| F1 | Dashboard aggregates, scoped per viewer |
| F2 | Unified requests feed |
| F3 | **`abilities` flags** on every main resource (replaces the "pending Phase 10" column) |
| F4 | Cross-employee attendance ranges |
| F5 | All-contracts list (HR) |
| F6 | Salary on the contract; current salary read-only for the employee and HR only |

---

## Report

### Routes the probe couldn't exercise (need a real record)

Access is per record (the record's policy / visibility service); see the matching module in `FRONTEND_GUIDE.md`:

`POST password-reset-requests/{passwordResetRequest}/approve`, `POST password-reset-requests/{passwordResetRequest}/reject`, `POST password-reset-requests/{passwordResetRequest}/cancel`, `PUT roles/{role}/permissions`, `POST termination-requests/{terminationRequest}/approve`, `POST termination-requests/{terminationRequest}/reject`, `POST termination-requests/{terminationRequest}/cancel`, `GET files/contracts/{contract}`, `GET documents/{document}/file`, `POST approval-steps/{approvalStep}/approve`, `POST approval-steps/{approvalStep}/reject`, `GET attachments/{attachment}/file`, `POST notifications/{notification}/read`, `GET attendance/imports/{batch}`, `GET complaints/{complaint}`, `POST complaints/{complaint}/raise`, `POST complaints/{complaint}/forward`, `POST complaints/{complaint}/take`, `POST complaints/{complaint}/assign`, `POST complaints/{complaint}/close`, `POST complaints/{complaint}/disclose`, `POST complaint-delegations/{delegation}/revoke`, `GET complaints/{complaint}/messages`, `POST complaints/{complaint}/messages`, `GET complaints/{complaint}/attachments`, `POST complaints/{complaint}/attachments`, `GET complaints/{complaint}/attachments/{attachment}/download`, `GET complaints/{complaint}/access-log`, `GET complaint-attachments/{attachment}/file`, `PATCH evaluation-criteria/{criterion}`, `GET evaluations/{evaluation}`, `PUT evaluations/{evaluation}/scores`, `POST evaluations/{evaluation}/submit`, `POST evaluations/{evaluation}/exclude`, `POST evaluations/{evaluation}/reopen`, `POST evaluations/{evaluation}/reassign`, `POST evaluations/{evaluation}/acknowledge`, `POST evaluations/{evaluation}/comment`, `POST evaluations/{evaluation}/hr-response`, `GET department-reports/{report}`, `PATCH department-reports/{report}`, `POST department-reports/{report}/refresh`, `POST department-reports/{report}/submit`, `PATCH letter-templates/{template}`, `GET thank-you-letters/{letter}`, `PATCH thank-you-letters/{letter}`, `POST thank-you-letters/{letter}/cancel`, `POST thank-you-letters/{letter}/approve`, `POST thank-you-letters/{letter}/acknowledge`, `GET thank-you-letters/{letter}/pdf-link`, `POST thank-you-letters/{letter}/signed-copy`, `GET letters/{type}/{id}/pdf`, `GET warnings/{warning}`, `POST warnings/{warning}/record`, `POST warnings/{warning}/dismiss`, `POST warnings/{warning}/respond`, `POST warnings/{warning}/propose`, `POST warnings/{warning}/decide`, `POST warnings/{warning}/inform`, `GET warnings/{warning}/pdf-link`, `POST warnings/{warning}/signed-copy`, `GET contract-renewals/{renewal}`, `POST contract-renewals/{renewal}/recommend`, `POST contract-renewals/{renewal}/decide`, `POST contract-renewals/{renewal}/inform`, `GET circulars/{circular}`, `POST circulars/{circular}/acknowledge`, `POST circulars/{circular}/withdraw`, `GET circulars/{circular}/recipients`, `GET memos/{memo}`, `POST memos/{memo}/withdraw`, `GET issues/{issue}`, `POST issues/{issue}/status`

