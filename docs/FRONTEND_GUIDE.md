# hr-front Developer Guide

What to build and how the flows connect. **Field-level detail lives in Swagger**: open `docs/openapi.json` (in this repo;
no backend needed) in [Swagger Editor](https://editor.swagger.io) or Postman, or use the live page `/docs/swagger` on a
local backend (not available in production). You can also generate a typed API client from `docs/openapi.json`. Every endpoint below is real (taken from
`php artisan route:list --path=api/v1`); paths are relative to `/api/v1`. Recent contract changes:
`../CHANGELOG.md`.

---

> **Language (V28):** the API answers in English unless the request sends `Accept-Language: ar`. hr-front must send
> `Accept-Language: ar` on **every** request (Arabic UI). Emails / notifications follow each user's saved language;
> PDFs and Word documents are always Arabic.

## 1. Getting started

### 1.1 Base URL and headers

| Item | Value |
|---|---|
| Base URL | `{API_HOST}/api/v1` |
| Auth header | `Authorization: Bearer <access token>` |
| Language | `Accept-Language: ar` or `en` (default **ar**). Messages, validation errors, labels and notification texts follow it. |
| Body | JSON, except uploads (`multipart/form-data`, see 1.7) |
| Credentials | Send cookies on **every** `auth/*` call: `fetch(..., { credentials: 'include' })` / axios `withCredentials: true` |
| Same site | Frontend and API must be on the same site (e.g. `hr.company.com` + `api.company.com`; dev: `localhost:5173` + `localhost:8000`) because the refresh cookie is `SameSite=Strict`. |

### 1.2 Authentication (access token + rotating refresh cookie)

| Step | Endpoint | Notes |
|---|---|---|
| Log in | `POST auth/login` `{login, password}` | `login` = email **or** employee number. `200 {data: {token, token_type: "Bearer", expires_in: 900, user}}` + sets cookie `hr_refresh_token` (HttpOnly, Secure, SameSite=Strict, Path=`/api/v1/auth`, 30 days). Keep the token **in memory** (JS never sees the cookie). Any failure → the same generic `422`; 5 failures/min → `429`. |
| Who am I | `GET auth/me` | `{id, name, email, locale, must_change_password, last_login_at, roles[], permissions[], employee: {id, employee_number, full_name_ar, full_name_en, department{id,name}, job_title{id,name}} \| null, managed_department_ids[]}`. Call after login/refresh and drive the menu from it (section 2). |
| Refresh | `POST auth/refresh` (no body, **no Bearer**, credentials included) | Same body as login + a **new** cookie (rotation; the old value is dead). `401` (cookie cleared) → go to login. Keep **one refresh in flight** (queue other calls). A second tab refreshing within 30 s gets `401` without logout: just retry. `429` after 30/min. |
| Expiry handling | — | The access token lives `expires_in` s (15 min). Refresh shortly before expiry, or on the first `401`, then **retry the failed call once**. |
| Log out | `POST auth/logout` (Bearer optional, credentials included) | Works even with an expired token (cookie only). `401` = already logged out. Also call `DELETE push-subscriptions` first if push is on. |
| Log out everywhere | `POST auth/logout-all` | |
| Change password | `POST auth/change-password` `{current_password, password, password_confirmation}` | Returns a **login-shaped body + new cookie**: replace the stored token. All other devices are logged out. Password: min 8, letters + numbers. |
| Temporary password | `user.must_change_password = true` | Only `auth/me`, `auth/change-password`, `auth/logout`, `auth/logout-all`, `auth/refresh` work; everything else → `403 {code: "password_change_required"}`. Show a forced "change password" screen. |
| Forgot password | `POST auth/forgot-password` `{email}` | Always the same `200` (no account enumeration). Users without email ask HR (`POST users/{id}/temporary-password`). |
| Reset link | Email links to `{FRONTEND_URL}/reset-password?token=…&email=…` | The page calls `POST auth/reset-password` `{token, email, password, password_confirmation}`; bad/expired token → `422` on `email`. Logs out every device. |
| Language | `PATCH auth/me/locale` `{locale: ar\|en}` | Language of emails / notifications for this user (login also saves it from `Accept-Language`). |
| Disabled account | any call | `403 {code: "account_disabled"}` → log out. |

### 1.3 Errors

All API errors are JSON.

| Status | Body | Frontend action |
|---|---|---|
| `401` | `{message}` | Refresh once and retry; if refresh fails → login. |
| `403` | `{message}` (+ `code` for `password_change_required` / `account_disabled`) | "Not allowed" toast; hide the button next time. |
| `404` | `{message}` | Not found **or not visible to you** (see 5.2). |
| `422` | `{message, errors: {field: [msg, …]}}` | Show `errors` next to fields. Business-rule failures also use `422` with a pseudo-field (e.g. `balance`, `request`, `evaluation`, `case`, `roles`, `scope`, `status`). Show unknown keys as a general alert. A misconfigured calendar returns `422 {code: "no_working_day"}`. |
| `429` | `{message}` | Throttled (login, refresh, logout, forgot/reset password). |

### 1.4 Pagination

Most lists: `?page=&per_page=` (default 15, max 100) and the standard Laravel shape:
`{data: [...], links: {first, last, prev, next}, meta: {current_page, from, last_page, links, path, per_page, to, total}}`.

Exceptions:
- `GET employees/{id}/request-history` uses **cursor** pagination: follow `links.next` / `meta.next_cursor` (no `total`).
- Not paginated (bounded): `departments/tree`, `calendar/working-days` (max 366 days), `employees/{id}/attendance`
  (max 93 days), `leave-calendar` (max 93 days), `employees/{id}/attendance/punches`, `evaluation-criteria`.

### 1.5 Dates, times, timezone

- The company timezone is **Asia/Baghdad**; all business dates are local.
- Dates: `Y-m-d`. Times of day: `H:i`. Timestamps: ISO 8601 with offset (e.g. `2026-11-20T09:15:00+03:00`).
- Weekend (default Friday) and holidays come from settings. Never hardcode them: use `GET calendar/working-days?from=&to=`.

### 1.6 File downloads (signed links)

Files are never served with the Bearer token. Ask for a link, then open it:

| File | Ask for the link | Notes |
|---|---|---|
| Request attachment (leave, needs, …) | `GET attachments/{id}/download` | Restricted (medical) files appear to managers as `{id, restricted: true}` only. |
| Employee document | `GET documents/{id}/download` | |
| Contract file | `GET contracts/{id}/file` | `404` when the contract has no file. |
| Employee photo | `GET employees/{id}/photo` | Usable in `<img src>`; `404` = no photo. |
| Complaint attachment | `GET complaints/{id}/attachments/{attachmentId}/download` | Access re-checked and logged at download. |
| Thank-you letter PDF | `GET thank-you-letters/{id}/pdf-link` | Drafts are watermarked. |
| Warning PDF | `GET warnings/{id}/pdf-link` | |

Response: `{"data": {"url", "expires_at"}}`; the URL is valid **5 minutes** and needs no token. Fetch it right before
opening (don't cache it). Never build `files/...`, `*/file` or `letters/{type}/{id}/pdf` URLs yourself.
Handover print view: `GET handovers/{id}/print` returns an Arabic HTML page (authenticated: fetch it with the Bearer
token and show it in a print window/iframe).

**Phase 10:** links carry an opaque signed `pw` parameter and die when the requester's password changes, the account is
disabled or must change its password (404 on the "unknown" routes, 403 `signed_link_unusable` on export files and
handover prints). Never cache or rebuild a link; ask for a new one when it fails. Export files and handover prints follow
the same pattern (`…/download-link` / `…/print-link` → `url`).

### 1.7 Uploads

`multipart/form-data`. Usual limits: PDF/JPG/PNG up to 10 MB (photos JPG/PNG ≤ 2 MB; attendance import ≤ 5 MB).
Multiple files: `attachments[]`. Endpoints that take files: leave requests (+ `leave-requests/{id}/attachments`),
administrative needs, fault reports (photo), employee photo, employee documents, contracts (`file`; to replace on update
send `POST contracts/{id}` with `_method=PATCH`), complaints attachments, handover scans, circulars, memos, warnings
(evidence, response file, signed copy), thank-you signed copy, attendance import.

---

### 1.8 Abilities (Phase 10, F3)

Show buttons from `abilities` on the record (or the list row), not from roles. A flag is computed from the same rule the
endpoint uses, for this viewer and this record now; it never depends on the body you'd send (a body error is still a
422), and a record you may not see is never returned, so no flag exists for it. Idempotent repeats (acknowledge again,
activate an active account) keep the flag `true`. The full table per resource is in `FRONTEND_HANDOFF.md`.

### 1.9 Labels: never show a code (V32)

Every code the API returns (a status, kind, level, type, condition, unit, role, permission, module …) has a phrase in
`GET labels`: `{"data": {"<group>": {"<code>": "<phrase>"}}}`, in the request language. Load it once per language after
sign-in (cache it; it only changes with a deploy) and look every code up there: **never show a code** on a screen. The
group is usually the field's name in snake_case (`leave_request_status`, `store_unit`, `audit_action`, `roles`,
`permissions`, `modules`). Fields that already carry text (`status_label`, `unit_label`, `grade_label`) are shown as
sent.

### 1.10 List exports in the browser (V31)

`POST exports {"list": "...", "format": "json", "filters": {...}}` answers `200 {"data": [rows]}` at once: the same
columns, order, access and filters as the Excel export, with **raw** values; build the CSV / Excel file in the browser.
Limits: the shared rate limit (5 exports per 10 minutes, all formats; `429`), and at most `HR_EXPORTS_JSON_MAX_ROWS`
rows (default 10,000; above it `422` on `filters`: narrow the filters). `store_workbook` and `room_inventory` are
Excel-only (`422` on `format`); official PDF / Word documents stay backend-generated (`202`, then `GET exports`).

**Formula injection (required):** before writing any text cell to CSV or Excel, prefix it with `'` when it starts with
`=`, `+`, `-`, `@`, a tab or a carriage return. Numbers stay numbers.


## 2. Roles → menu

### 2.1 Detecting the user

From `GET auth/me`:
- `roles[]`: `employee`, `hr`, `ceo`, `deputy_ceo`, `system_admin`, `storekeeper`. Roles stack (e.g. `employee` +
  `hr`); every account with an employee record has `employee`. One active `ceo` and one active `deputy_ceo` at most,
  never the same person, never together with `hr`.
- **Department manager is not a role**: `managed_department_ids` is non-empty (all managed departments **and their
  subtrees**). Many "my team" screens depend on it.
- `permissions[]`: effective permissions. **Prefer permissions over role names** to show buttons. System admins can
  change role permissions, so the defaults below can differ per installation.
- `employee` is `null` for accounts without an employee record (e.g. a system admin): hide the "my …" screens.
- Some rights belong to a **role, not a permission**: the complaint channels (`ceo`, `deputy_ceo`), the complaint access-log
  oversight and the monthly complaint counts (`deputy_ceo`), complaint settings (`hr`), role grants of ceo / deputy_ceo /
  hr / system_admin (`ceo`), sensitive account actions (V7: `ceo` / `deputy_ceo`).

### 2.2 Default permissions per role

| Role | Default permissions |
|---|---|
| employee | none (self-service only) |
| hr (Administration & HR) | employees.view_all, employees.manage, employees.view_financial, accounts.manage, organization.manage, contracts.view_all, contracts.manage, documents.view_all, documents.manage, document_types.manage, schedules.view_all, schedules.manage, settings.manage, audit.view, leave_types.manage, leave.view_all, leave_balances.manage, leave.record_any_date, approval_chains.manage, delegations.manage, requests.view_all, fault_reports.manage, attendance.view_all, attendance.manage, attendance.devices, store.manage_catalog, store.adjust_stock, store.view_all, custody.view_all, custody.write_off, inventory.manage, roles.grant_storekeeper, evaluations.view_all, evaluations.respond, performance.manage, department_reports.view_all, letters.templates.manage, thank_you.draft, warnings.manage, contracts.renewals.manage, circulars.publish_org, circulars.view_all, memos.view_all, issues.manage |
| ceo | employees.view_all, attendance.view_all, thank_you.draft, thank_you.approve (+ complaint channel `ceo`, complaint delegations, role grants of the protected roles, V7 account actions) |
| deputy_ceo | employees.view_all, attendance.view_all, warnings.decide, contracts.renewals.decide, performance.monitor (+ complaint channel `deputy_ceo`, the access-log oversight, the monthly complaint counts, V7 account actions, approving letters to the CEO) |
| system_admin | roles.manage (ordinary permissions only, V8), settings.manage, audit.view (values hidden, V11). Device registration is HR only (security audit G-05). |
| storekeeper | store.manage_catalog, store.receive_stock, store.handover, store.view_all, custody.view_all, custody.manage |

### 2.3 Menu per role (default permissions)

✔ = show the section. Department manager = `managed_department_ids` non-empty (any role).

| Menu section | employee | dept. head | hr | ceo | deputy_ceo | system_admin | storekeeper |
|---|---|---|---|---|---|---|---|
| My profile, documents, contracts, custody, request history | ✔ | ✔ | ✔ | ✔ | ✔ | –¹ | ✔ |
| My requests (leave, needs, corrections, items, memos, fault reports) | ✔ | ✔ | ✔ | ✔ | ✔ | –¹ | ✔ |
| My attendance | ✔ | ✔ | ✔ | ✔ | ✔ | –¹ | ✔ |
| Approvals inbox + my decisions | ✔² | ✔ | ✔ | ✔² | ✔² | – | ✔² |
| Delegations | – | ✔ | ✔ (all) | – | – | – | – |
| Team (employees, attendance, leave calendar, balances) | – | ✔ (subtree) | ✔ (all) | employees + attendance | employees + attendance | – | – |
| Employees admin (create/edit/terminate, contracts, documents) | – | – | ✔ | view | view | – | – |
| Termination requests (protected accounts, V19) | – | – | ✔ (submit) | ✔ (decide) | ✔ (decide) | – | – |
| Organization (departments, job titles) | view | view | ✔ | view | view | view | view |
| Schedules, holidays, leave types, approval chains | – | – | ✔ | – | – | – | – |
| Attendance admin (imports, unmatched, punches, devices, quarantine) | – | – | ✔ | – | – | – | – |
| Store & custody | catalog + my requests | + team requests, follow-up, counts | ✔ (catalog, stock, write-offs, counts, close) | – | – | – | ✔ (catalog, receipts, handovers, custody) |
| Complaints | ✔ (file, mine) | + handling | + handling (HR channel) | + very confidential, delegations | + against the CEO, monthly counts, access-log oversight | – | ✔ |
| Evaluations | mine | + to evaluate, department reports | all, criteria, reopen / reassign, HR responses | – | monitor (consistency, cycles) | – | mine |
| Letters: thank-you | mine | team (title + date) | all, draft | draft + approve | approve (letters to the CEO) | – | mine |
| Letters: warnings & templates | mine | recommend (team) | manage, templates | decide (cases about the Deputy) | decide | – | mine |
| Contract renewals | – | – | ✔ (recommend, inform) | decide (cases about the Deputy) | decide | – | – |
| Circulars | received | + publish to my department | publish org-wide, all | received | received | – | received |
| Memos & issues | ✔ | + team | all, manage issues | ✔ | ✔ | – | ✔ |
| Fault reports | ✔ (report, mine) | + my departments | manage all | ✔ | ✔ | – | ✔ |
| Settings | – | – | ✔ | – | – | ✔ | – |
| Audit log | – | – | ✔ (all values) | – | – | ✔ (values hidden) | – |
| Users & roles | – | – | accounts of employees, grant storekeeper | grant protected roles; accounts of hr / sysadmin / the Deputy | accounts of hr / sysadmin / the CEO | ordinary permissions | – |

¹ Only when the account has an employee record. ² Approval steps can target any role configured in `approval-chains`
(default: department head → hr): show the inbox to everyone and let it be empty.

---

## 3. Screens by module

Conventions in the tables: **Who** = who may call it (else 403/404). Button rules = when to enable a button; the API
re-checks everything, so a disabled button is only a convenience.

### 3.1 Profile & employee file

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| My profile | users with an employee record | `GET me/profile` (404 without one), `GET employees/{id}/photo` | |
| Employee file (tabs) | the employee, their managers (subtree), `employees.view_all` | `GET employees/{id}`, `GET employees/{id}/job-history`, `GET employees/{id}/documents`, `GET employees/{id}/contracts`, `GET employees/{id}/custody`, `GET employees/{id}/leave-balances`, `GET employees/{id}/schedule?date=`, `GET employees/{id}/attendance…`, `GET employees/{id}/evaluations/summary?year=` | Financial fields only for `employees.view_financial` (and oneself). Contracts tab: the employee + `contracts.view_all` only (managers get 403: hide the tab). Documents tab: managers only see types `visible_to_manager` (never financial ones; warnings and contract letters are hidden from managers). |
| Request history (tab) | the employee, their managers, `requests.view_all` (all types); holders of one per-type right (`leave.view_all`, `store.view_all`, `attendance.view_all`, `memos.view_all`, `fault_reports.manage`) see only those types; others 404 | `GET employees/{id}/request-history` (cursor pagination) | One timeline of leave, hourly leave, administrative needs, item requests, fingerprint corrections, memos and fault reports (never complaints). Status, pending step, submitter, final decision, outcome; no reasons or attachments. Click → the request's own screen. |
| Decisions log | own; another user via `?user_id=` / `?employee_id=` for `requests.view_all` or a manager above that person | `GET approvals/decisions?request_type=&decision=approved\|rejected&from=&to=` | The approvals/rejections the user made (incl. as delegate: `on_behalf_of`). Newest first. Open the request with `request.request_type` + `request.subject_id`. |

### 3.2 Organization

| Screen | Who | Endpoints | Buttons |
|---|---|---|---|
| Department tree | everyone | `GET departments/tree`, `GET departments/{id}` | |
| Departments admin | `organization.manage` | `GET departments`, `POST departments`, `PATCH departments/{id}` (`manager_employee_id: null` removes the manager), `POST departments/{id}/activate`, `POST departments/{id}/deactivate` | Deactivate fails (422) while it has active employees/sub-departments (the error lists them). Activate fails while the parent is inactive. |
| Job titles | read: everyone; write: `organization.manage` | `GET/POST job-titles`, `PATCH job-titles/{id}`, `DELETE job-titles/{id}` | Delete only while unused (else 422 → offer `is_active: false`). |

### 3.3 Employees, documents, contracts

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Employee list | `employees.view_all` (all) or a manager (subtree); others 403 | `GET employees` | |
| Create employee | `employees.manage` | `POST employees` | Also creates the login account: show `account.temporary_password` **once** to HR. |
| Edit employee | `employees.manage` | `PATCH employees/{id}`, `POST employees/{id}/photo` | Changing department/job title opens a new job-history period from `effective_date`. |
| Terminate | `employees.manage` | `GET employees/{id}/termination-checks` (open custody warning), then `POST employees/{id}/terminate` | Blocked (422) while the employee manages a department. Disables the login. |
| Documents | view: see 3.1; upload/delete/restore: `documents.manage` | `POST employees/{id}/documents`, `DELETE documents/{id}`, `POST documents/{id}/restore`, `GET documents/{id}/download` | `expires_on` only for types with an expiry. |
| Document types | read: everyone; write: `document_types.manage` | `GET/POST document-types`, `PATCH document-types/{id}` | Never deleted: `is_active: false`. |
| Contracts | view: the employee + `contracts.view_all`; write: `contracts.manage` | `GET/POST employees/{id}/contracts`, `PATCH contracts/{id}`, `DELETE contracts/{id}` (soft), `GET contracts/{id}/file` | `ends_on` required for `fixed_term` and `trainee`; no overlaps. Employment types: permanent, fixed_term, part_time, trainee. |

**Phase 10:** HR's all-contracts screen is `GET contracts` (filters `status`, `ends_before`, `employment_type`; HR may sort
and filter by salary). `current_salary` / `salary` are **absent** for everyone but the employee and HR: treat a missing
key as "not shown", never as 0. On an open renewal / termination case the decider also sees that one salary while it
awaits their decision.

### 3.4 Work calendar, schedules, holidays

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Company calendar | everyone | `GET calendar/working-days?from=&to=` | Per date: weekend / holiday / working day. |
| Holidays | read: everyone; write: `schedules.manage` | `GET holidays?year=`, `POST holidays`, `PUT/PATCH holidays/{id}`, `DELETE holidays/{id}` | Yearly-repeating holidays ≤ 31 days. |
| Work schedules | `schedules.view_all`; write `schedules.manage` | `GET/POST schedules`, `GET schedules/{id}`, `PUT/PATCH schedules/{id}`, `DELETE schedules/{id}` | Hours are **versioned**: `current_version` + `versions[]`; sending `days` requires `effective_from`. Night shifts: `crosses_midnight`. Delete blocked while in use. |
| Assignments | same | `GET/POST schedule-assignments`, `PUT/PATCH/DELETE schedule-assignments/{id}` | Scope company / department / employee; precedence employee > department (nearest) > company. |
| Overrides (e.g. Ramadan) | same | `GET/POST schedule-overrides`, `PUT/PATCH/DELETE schedule-overrides/{id}` | Everyone or targeted departments/employees; most specific wins. |
| Employee schedule | the employee, managers, `schedules.view_all` | `GET employees/{id}/schedule?date=` | `hours` null on weekends/holidays. |

### 3.5 Approval inbox & delegations (generic for all request types)

All approval-based requests (leave, administrative needs, fingerprint corrections, item requests, memos) are decided
through the **same two endpoints**.

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Inbox | everyone (usually managers and hr) | `GET approvals/inbox` | Oldest first. Each row: `step`, `acting_as` (`assignee` \| `delegate` \| `role`), `request` {id, request_type, subject_id, status, requester (with department), submitted_by, submitted_at}. Never your own requests. |
| Approve / reject | the step's approver | `POST approval-steps/{stepId}/approve` `{note?}`, `POST approval-steps/{stepId}/reject` `{reason}` (required) | Returns the approval with its steps. Show "on behalf of …" when `acting_as = delegate`. Item requests: the final approver may lower quantities first (`PATCH item-requests/{id}/lines`). |
| Request detail (any type) | see each module | the module's `GET …/{id}` | Every detail has the approval steps + timeline. Step statuses: `waiting`, `pending` (current), `approved`, `rejected`, `skipped`. Instance statuses: `pending`, `approved`, `rejected`, `cancelled`, `completed`. |
| Delegations | managers (own); `delegations.manage` (any manager) | `GET delegations?include_revoked=1`, `POST delegations`, `POST delegations/{id}/revoke` | A manager lets one active employee approve their steps between two dates (from today). One per manager at a time. |
| Approval chains | `approval_chains.manage` | `GET approval-chains`, `GET/PATCH approval-chains/{id}`, `PUT approval-chains/{id}/steps` | Steps: `department_manager` or `role`. Changes apply to new requests only. An inactive chain blocks submissions of its type (422). |

**Schedule overrides needing a second person (Phase 10):** a new override covering a past date (or today after a
target's workday started), an edit of an applied override (`202`, `changes_pending: true`, the proposal in
`pending_changes`; the top-level fields stay what applies), and a deletion (`202`, `deletion_pending: true`) all wait for
another HR member / the CEO / the Deputy (`POST schedule-overrides/{id}/approve`). Show the pending state and who must
approve; the CEO / Deputy see only what waits for them. An approver may instead **reject** it with a note
(`POST …/reject`), and the requester may **withdraw** it (`POST …/withdraw`); only the pending part is discarded.

### 3.5b Requests feed (Phase 10, F2)

`GET requests/feed?scope=mine|team|awaiting_me`. Rows: `{type, id, employee: {id, name}, status, submitted_at,
leave_type, abilities: {decide, withdraw, cancel}}`; `type` is `leave_request`, `administrative_need`,
`fingerprint_correction`, `item_request`, `memo` or `fault_report`: open the row with the type's own endpoint.
`decide: true` means a step waits for you (decide it in `approvals/inbox`). `team` = the departments you head (never your
own requests), plus every type whose view-all permission you hold; the CEO and the Deputy get only the departments they
head. A restricted leave type reads `{id: null, code: null, name: "Leave"}`. Paging: pass `meta.next_cursor` as
`cursor`; no totals: don't show counts.

### 3.6 Leave

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| New leave request | oneself; a manager for staff (on behalf, `employee_id`); HR records for anyone | `GET employees/{id}/leave-types/available?date=`, `POST leave-requests/quote` (dry run, call on every form change), `POST leave-requests` (multipart) | Body: `leave_type_id, starts_on, ends_on?, day_part (full\|hours), starts_at?, ends_at?` (hourly: same day, `H:i`, 15-min steps), `reason`, `attachments[]`. Quote returns days, `balances[]` (before/after/sufficient) and `attachment_required`. Disable submit when `sufficient = false`. HR (`leave.record_any_date`) for another employee: recorded and **approved immediately**. |
| My / team leave list | own, on-behalf, subtree; `leave.view_all` all | `GET leave-requests` (filters employee, department, status, type, from/to) | Statuses: pending, approved, rejected, cancelled, completed. Managers don't see restricted-type reasons. |
| Leave detail | employee, submitter, managers, `leave.view_all`, step approvers | `GET leave-requests/{id}` | Buttons: **Withdraw** (pending; employee/submitter) `POST …/withdraw`; **Cancel** (approved, before the first day; employee or HR) `POST …/cancel`; **Shorten** (approved; HR) `POST …/shorten` `{ends_on}`; **Add attachment** (pending: employee/submitter; HR also when approved, e.g. medical report) `POST …/attachments`. |
| Leave calendar | managers (subtree, without themselves), `leave.view_all` | `GET leave-calendar?from=&to=` (≤ 93 days) | Restricted types (sick, maternity) appear to managers as "on leave" with `leave_type: null`. |
| Balances | the employee, managers, `leave.view_all` | `GET employees/{id}/leave-balances?date=`, `GET employees/{id}/leave-balances/history?…`, team: `GET leave-balances` | Pending requests are `reserved` (already deducted from `available`). |
| Balance admin | `leave_balances.manage` | `POST employees/{id}/leave-balances/opening`, `POST employees/{id}/leave-balances/adjustments` (reason), `GET/POST employees/{id}/leave-entitlements`, `DELETE leave-entitlements/{id}` | |
| Leave types | read: everyone; write: `leave_types.manage` | `GET/POST leave-types`, `PATCH leave-types/{id}`, `GET/PUT leave-types/{id}/entitlements` | Never deleted (`is_active: false`). |

### 3.7 Administrative needs & fault reports

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Administrative needs | own / on behalf; list: own, submitted, subtree; `requests.view_all` all | `GET/POST administrative-needs`, `GET administrative-needs/{id}`, `POST …/{id}/withdraw` | Chain: manager → Administration (approve = completed with optional note; reject needs a reason). Statuses: pending, rejected, cancelled, completed. |
| Fault reports | report: any employee; list: own + departments I manage; `fault_reports.manage` all | `GET/POST fault-reports` (optional photo, optional `custody_record_id`), `GET fault-reports/{id}`, `POST fault-reports/{id}/status` `{status, note?}` | No approval chain: goes straight to Administration. Statuses: open → in_progress → resolved \| closed_not_fault (note required); final states can't change. |

### 3.8 Attendance

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| My attendance | the employee (and managers / `attendance.view_all` for others) | `GET employees/{id}/attendance?from=&to=` (≤ 93 days), `GET employees/{id}/attendance/monthly?year=&month=`, `GET employees/{id}/attendance/punches?from=&to=` | Day statuses: present, absent, incomplete, on_leave, holiday, weekend, not_scheduled. Days not computed yet are absent from the list. |
| Team day | managers (subtree), `attendance.view_all` | `GET attendance/department?department_id=&date=` | |
| Team month | same | `GET attendance/monthly?department_id=&year=&month=` | Per employee + department total. |
| Fingerprint corrections | own / on behalf; list: own, submitted, subtree; `attendance.view_all` all | `GET/POST attendance/corrections`, `GET attendance/corrections/{id}`, `POST …/{id}/withdraw` | Approval-based. One per day, from the day up to N working days after it (setting). Reason required. Statuses: pending, approved, rejected, cancelled. |
| Manual punches (HR) | `attendance.manage` | `POST attendance/punches`, `PATCH attendance/punches/{id}` (change time = void + new punch, 201), `POST attendance/punches/{id}/void` | Voided punches stay visible (`is_voided`, who/when/why). Sources: device, import, manual, correction. |
| Imports (HR) | `attendance.manage` | `POST attendance/imports` (multipart, ZKTeco attlog or CSV `fingerprint_id,punched_at`), `GET attendance/imports`, `GET attendance/imports/{id}` | The upload response is the only place with invalid-line details. |
| Unmatched punches (HR) | `attendance.manage` | `GET attendance/unmatched-punches`, `POST attendance/unmatched-punches/link` | Links a fingerprint ID to an employee and recalculates. |
| Devices | `attendance.devices` (hr) | `GET/POST attendance/devices`, `GET/PATCH attendance/devices/{id}`, `POST attendance/devices/{id}/approve` | Never deleted: `is_active: false`. Serial can't change. A new device or an IP change is `approval_status: pending` until **another** person approves it (not its registrant / last IP changer); its punches stay quarantined meanwhile (G-46). |

**Disputed absence (owner decision, 2026-11-22: no separate flow).** An employee who thinks an absence or a missing
punch is wrong has two ways, both existing:

| Case | What the employee does | Endpoint |
|---|---|---|
| The day is wrong (absent, or one punch missing) and they were at work | Submit a **fingerprint correction** for that date with the times they were there (`requested_in` and/or `requested_out`) and a **reason** (required); it goes through the normal approval chain and, once approved, the day is recalculated | `POST attendance/corrections` `{date, requested_in?, requested_out?, requested_out_next_day?, reason}` |
| Anything else (e.g. the device was down, a wrong rule) | Write a **memo of type `problem`**; it becomes a tracked issue for HR | `POST memos` `{type: "problem", subject, body}` |

Show both from the "Recorded absent" / "Missing punch" notification and from the attendance day view; the correction
deadline from `attendance_incomplete` applies.

**Phase 10:** the department grid takes a range: `from` / `to` (≤ 93 days) and optionally `employee_id`; rows per
employee per day, paged by employee. The CEO / Deputy see the pending devices waiting for their approval in
`GET attendance/devices`.

### 3.9 Store, item requests, handovers, custody, inventory

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Catalog | everyone (quantities only for `store.view_all`) | `GET store/categories`, `GET store/items`, `GET store/items/{id}`; write: `POST store/categories`, `PATCH store/categories/{id}`, `POST store/items`, `PATCH store/items/{id}` (`store.manage_catalog`); `GET store/items/{id}/units`, `GET store/items/{id}/movements` (`store.view_all`) | Employees see `availability` (available / out_of_stock). Kinds: consumable, returnable. Never deleted. |
| Stock (storekeeper / hr) | `store.receive_stock` / `store.adjust_stock` / `custody.write_off` | `POST store/receipts`, `POST store/adjustments` (reason), `POST store/write-offs` (reason) | Never below zero (422). |
| Item requests | request: oneself, a manager on behalf, or shared custody (`for_department_id`: the department's manager / follow-up person) | `GET/POST item-requests`, `GET item-requests/{id}`, `POST …/{id}/withdraw` | Approval: manager → Administration. Final approver: **Lower quantities** `PATCH …/{id}/lines` before approving. Statuses: pending, approved, rejected, cancelled, partially_handed_over, handed_over, closed. |
| Storekeeper queue | `store.handover` | `GET item-requests?ready=1`, `POST item-requests/{id}/handovers` (partial allowed) | Administration: **Close the rest** `POST item-requests/{id}/close` (`store.adjust_stock`). |
| Handovers | list: see docblock; direct: `store.handover` | `GET/POST handovers`, `GET handovers/{id}`, `GET handovers/{id}/print`, `POST handovers/{id}/acknowledge` (receiving employee, once), `POST handovers/{id}/attachments` (signed scan) | Numbered `HO-YYYY-NNNN`. Until acknowledged the custody is not the employee's responsibility: show an **Acknowledge** button to the receiver. |
| Custody | the holder, their managers, `custody.view_all` | `GET employees/{id}/custody?status=all`, `GET departments/{id}/custody` | Buttons: **Return** `POST custody/{id}/return` (`custody.manage`; good → stock, damaged → Administration decides), **Transfer** `POST custody/{id}/transfer` (`custody.manage`), **Write off** `POST custody/{id}/write-off` (`custody.write_off`, reason), **Decide damaged return** `POST custody-returns/{id}/decision` (`custody.write_off`: repaired / written_off). Statuses: open, returned, written_off, transferred. |
| All custody (admin) | `custody.view_all` (hr, storekeeper) | `GET custody?status=open\|returned\|written_off\|transferred&holder_type=&employee_id=&department_id=&item_id=` | Default status = all. Rows include the holder and `open_quantity`. |
| Custody record detail | personal: the holder, their managers; shared: the department's managers / follow-up person; `custody.view_all` | `GET custody/{id}` | The handover (number, acknowledged), returns, write-offs and inventory-count history. |
| Damaged returns queue (Administration) | `custody.write_off` or `custody.view_all` | `GET custody-returns?status=pending_decision\|decided&condition=&employee_id=` | `pending_decision` = damaged, not yet decided, **oldest first** (the work queue). Each row embeds the custody record. Decide with `POST custody-returns/{id}/decision`. |
| Custody follow-up person | the department manager or `inventory.manage` | `PUT departments/{id}/custody-follower` | |
| Inventory counts | schedules + review: `inventory.manage`; fill/submit: the department's follow-up person or managers | `GET/POST inventory-schedules`, `PATCH inventory-schedules/{id}`, `GET inventory-counts`, `GET inventory-counts/{id}`, `PUT inventory-counts/{id}/lines`, `POST …/{id}/submit`, `POST …/{id}/review` | Statuses: open → submitted → reviewed. |

**Phase 10:** item requests show `number` (`IR-YYYY-NNNN`). Print a handover in a new tab via
`GET handovers/{id}/print-link` → open `url` (no token, 5 minutes).

**Pickers:** the storekeeper picks a recipient for direct handovers and custody transfers with
`GET store/recipients?search=` (V25; active employees only: id, name, employee number, department). Upload pickers
hide document types with `is_system: true` (system documents are created by the app only).

### 3.10 Complaints (most sensitive)

Rules for the whole module:
- **A complaint you may not see is always `404`**, never 403. Lists and counters only include what you may see.
- **Never show a handler's name to the complainant**: the API returns a role label only ("Department manager",
  "Administration & HR", "CEO", "Deputy CEO").
- The response shape depends on `viewer_role`: `complainant`, `handler`, `disclosed`.
- Notifications about complaints are content-free (push shows a generic text).
- Levels: `normal` → department head, then HR; `confidential` → HR; `very_confidential` → the CEO alone;
  `ceo_accused` (against the CEO or the CEO's office) → the Deputy CEO alone. The complainant can't pick `ceo_accused`:
  it is forced by the accused.
- Against the Deputy CEO → very confidential (CEO only, never a CEO delegate). Naming both the CEO and the Deputy CEO,
  or the Deputy CEO also concerned → 422 on `accused` ("contact management directly"): show it as a message.
- A vacant CEO / Deputy CEO seat, or no eligible HR handler: the complaint is accepted and waits (no handler yet); nothing to show differently.

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| File a complaint | any employee, for themselves (no anonymity, no on-behalf) | `GET complaints/accused-options?search=`, `POST complaints/level-preview`, `POST complaints` | 1–5 accused (employees and/or departments). Call the preview whenever the accused change: show the **minimum level** they force (e.g. the complainant's manager → confidential; Administration/HR staff → very_confidential; the CEO → ceo_accused, the Deputy CEO alone). The complaint can't be filed lower; filing raises it automatically. Numbered `CMP-YYYY-NNNN`. |
| My complaints / handling | everyone | `GET complaints?scope=mine\|handling\|all`, `GET complaints/dashboard` | Statuses: open, in_progress, closed. Levels: normal, confidential, very_confidential, ceo_accused. |
| Complaint detail | complainant, current handlers, disclosed people | `GET complaints/{id}` (every read is logged) | Handler buttons: **Take** `POST …/take` (become the assigned handler → in_progress), **Assign** `POST …/assign` (to another current handler), **Forward to Admin & HR** `POST …/forward` (a department manager, normal level only; loses access), **Raise level** `POST …/raise` (complainant while open, or a handler; never lower; ceo_accused only when the CEO is accused; earlier handlers lose access), **Close** `POST …/close` (closing note the complainant reads; final; optionally disclose), **Disclose** `POST …/disclose` (after closing: chosen accused people or the accused's manager see status + closing note). |
| Messages | complainant: `shared` only; handlers: `shared` or `internal` | `GET/POST complaints/{id}/messages` | Read-only after closing. Mark internal messages clearly in the handler view. |
| Attachments | same audiences | `GET/POST complaints/{id}/attachments`, `GET complaints/{id}/attachments/{attachmentId}/download` | PDF/JPG/PNG ≤ 10 MB, encrypted at rest. |
| Access log | current handlers | `GET complaints/{id}/access-log` | Full metadata (who / when / action / ids). |
| Access-log oversight | `deputy_ceo` role | `GET complaint-access-logs?complaint_ref=` | Group rows by `complaint_ref` (opaque). For complaints the Deputy CEO doesn't handle: no complaint id, level, number or people; `action` is `viewed` / `updated`; actors `complainant` / `accused` / `disclosed` / `assigned_handler` are masked; anyone else is named with `user_role`. Never link a row to a complaint screen. |
| Complaint delegations | the CEO, personally | `GET/POST complaint-delegations`, `POST complaint-delegations/{id}/revoke` | `channel: ceo` only; the Deputy CEO can't be a delegate. |
| Monthly counts | `deputy_ceo` role | `GET complaints/stats/monthly?year=&month=` | Counts only; 1–2 shown as `"<3"`. |
| Complaint settings | `hr` role | `PATCH settings` (`complaints_escalation_user_id`, `complaints_overdue_working_days`) | |

### 3.11 Evaluations, department reports, cycles

Privacy: an evaluation is visible **only** to the employee (once submitted), their evaluator and managers above, and
Admin/HR. Anyone else (including the CEO and the Deputy CEO) gets **404**. Nobody acts on their own form.

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Evaluations list | everyone (filtered) | `GET evaluations?scope=mine\|to_evaluate\|all&cycle_id=&department_id=&employee_id=&status=&year=&month=` | Statuses: draft, submitted, acknowledged, excluded. `to_evaluate` = the evaluator's forms (Administration fills top-level managers' forms). |
| Evaluation form | viewers above | `GET evaluations/{id}` | Criteria (frozen per cycle) with `grade` 1–5 + `grade_label` (Weak, Acceptable, Good, Very good, Excellent / ضعيف … ممتاز); `attendance` (live on drafts, frozen at submission); comment, HR response; `comment_history` = **earlier** comments/responses from before a reopen (label them as earlier). |
| Evaluator actions | the evaluator (draft) | `PUT evaluations/{id}/scores` (partial saves OK), `POST …/submit` (all criteria graded), `POST …/exclude` `{reason}` | Excluded counts as done. |
| Employee actions | the employee | `POST …/acknowledge` (submitted), `POST …/comment` `{comment, is_objection}` | Comment once, within 5 working days of the (re)submission. |
| HR response | `evaluations.respond` | `POST …/hr-response` `{response}` | Once, after a comment. |
| Administration | `performance.manage` | `POST …/reopen` `{reason}` (submitted/excluded, until acknowledged, never in a frozen year → 422), `POST …/reassign` `{evaluator_employee_id}` (draft) | |
| Year summary | the employee, managers, Admin/HR (others 404) | `GET employees/{id}/evaluations/summary?year=` | `data: null` until generated. Averages per criterion + overall (number + word). Frozen when December is complete (31 Jan at the latest). |
| Criteria | read: everyone; write: `performance.manage` | `GET evaluation-criteria?include_inactive=1`, `POST evaluation-criteria`, `PATCH evaluation-criteria/{id}` | Apply from the next cycle. |
| Department reports | `department_reports.view_all` or the department's managers | `GET department-reports`, `GET department-reports/{id}`, manager: `PATCH …/{id}` (notes, draft), `POST …/{id}/refresh`, `POST …/{id}/submit` | Sections are a compiled snapshot; frozen at submit. A department's cycle is complete when its evaluations are done **and** the report is submitted. |
| Cycles (monitor) | `performance.monitor` | `GET performance/cycles`, `GET performance/cycles/{id}` | Per department: evaluations done/total, report status, complete, **Late** flag. |
| Consistency report | `performance.monitor` | `GET performance/consistency?year=&month=` | Per evaluator: `{evaluator, forms, done, completion_rate, uniform_grades}` (`uniform_grades`: a flag instead of a grade distribution, security audit). Never individual grades. |

### 3.12 Letters: templates, thank-you letters, warnings

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Letter templates | `letters.templates.manage` (hr) | `GET/POST letter-templates?kind=&is_active=`, `PATCH letter-templates/{id}` | Plain text with `{{placeholders}}`. Kinds: thank_you, warning_note, warning, final_warning, contract_renewal, contract_non_renewal. A new template deactivates the previous active one of its kind. |
| Thank-you letters | drafters (HR, the CEO) and HR: all; the employee: own issued; managers: staff's issued as title + date only | `GET/POST thank-you-letters`, `GET/PATCH thank-you-letters/{id}`, `POST …/cancel`, `POST …/approve`, `POST …/acknowledge`, `POST …/signed-copy`, `GET …/pdf-link` | Statuses: draft, issued, cancelled. **Edit / Cancel**: `thank_you.draft`, draft only. **Approve (= issue)**: the CEO (`thank_you.approve`); a letter **to the CEO** is approved by the **Deputy CEO**. Numbers it `TL-YYYY-NNNN`. Nobody drafts or approves their own letter (403). **Acknowledge**: the employee once issued. **Signed copy**: drafters, the CEO or HR once issued. Managers never download. |
| Warnings | start: HR (recorded at once) or a manager (recommendation for staff) | `GET/POST warnings`, `GET warnings/{id}`, `POST …/record`, `/dismiss`, `/respond`, `/propose`, `/decide`, `/inform`, `/signed-copy`, `GET …/pdf-link` | `view`: `full` (HR and the decider), `employee`, `recommender` (status + final level). Outside `full`, proposed / approved / rejected show as `under_review` until HR informs. Flow: recommended → HR `record` (or `dismiss` with a reason) → recorded → employee `respond` (3 working days) → awaiting_proposal → HR `propose` → proposed → **Deputy CEO** `decide` (cases about the Deputy: the **CEO**; HR never decides) → HR `inform` → informed (+ `signed-copy`). Nobody acts on their own case (403). |

### 3.13 Contract renewals

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Renewal cases | `contracts.renewals.manage` (HR) or the decider (`contracts.renewals.decide`: the Deputy CEO; the CEO for cases about the Deputy); managers 403 | `GET contract-renewals?status=`, `GET contract-renewals/{id}` | Opened 30 days before a contract ends. Statuses: awaiting_recommendation → awaiting_decision → decided → informed (or cancelled). `decision_due_on` = alert + 5 working days. The subject of a case gets 404 on every renewal endpoint. HR must mark "informed" within `contract_renewal_inform_working_days` (default 2) after the decision. |
| Buttons | | **Recommend** (HR) `POST …/recommend` · **Decide** (the Deputy CEO / the CEO as above) `POST …/decide` · **Inform** (HR) `POST …/inform` | As before. |

### 3.14 Circulars

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Inbox / sent / all | recipients; authors (`box=sent`); `circulars.view_all` (`box=all`) | `GET circulars?box=received\|sent\|all&pending_acknowledgment=1` | Withdrawn circulars stay listed (`withdrawn_at`, `withdraw_reason`). |
| Detail | recipients, the author, `circulars.view_all` | `GET circulars/{id}` (records my first read) | `my_receipt: {read_at, acknowledged_at}`. **Acknowledge** `POST …/acknowledge` when `requires_acknowledgment` and not withdrawn. |
| Publish | a manager: `scope=department` + `department_id`; `circulars.publish_org`: `department_heads`, `all_employees`, `departments` + `department_ids[]` | `POST circulars` (multipart with `attachments[]`) | Numbered `CR-YYYY-NNNN`. Recipients frozen at publishing; `department_heads` always requires acknowledgment. No editing. |
| Recipients | the author, `circulars.view_all` | `GET circulars/{id}/recipients?acknowledged=0\|1` | Read / acknowledgment state. |
| Withdraw | the author or `circulars.publish_org` | `POST circulars/{id}/withdraw` `{reason}` | Recipients are notified. |

### 3.15 Memos & issues

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Memos | submit: oneself or a manager for staff (`employee_id`); view: employee, submitter, managers, `memos.view_all`, approvers | `GET memos?status=&type=&mine=1`, `POST memos`, `GET memos/{id}`, `POST memos/{id}/withdraw` | Types: `leave` (needs `leave_type_id`, `starts_on`, `ends_on?` or hourly `starts_at`/`ends_at`) and `problem`. Approval: manager → Administration via `approval-steps`. At final approval a leave memo becomes an **approved leave request** (`converted_leave_request_id`); if the leave can't be recorded the approval fails (422) and the memo stays pending. A problem memo becomes an issue (`converted_issue_id`). Statuses: pending, converted, rejected, cancelled. Numbered `MM-YYYY-NNNN`. |
| Issues | the reporter, their managers, `issues.manage` / `memos.view_all` | `GET issues?status=`, `GET issues/{id}` (with history), `POST issues/{id}/status` `{status, note?}` (`issues.manage`) | open → in_progress → resolved \| closed (open may go straight to resolved/closed); note required to close; final states can't change. Numbered `IS-YYYY-NNNN`. |

### 3.16 Settings, audit log, users & roles

**CEO and Deputy CEO (V24):** they also read `GET users` and `GET users/{id}`, read-only, as the executive row (name,
email, roles, active, last login, employee number). Show action buttons only from `abilities`; the Deputy never gets
`roles` (granting protected roles is the CEO's).

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Settings | view: `settings.manage` or `attendance.manage` | `GET settings`, `PATCH settings` (only the keys to change) | Per-key rights: `weekend_days` → `settings.manage`; attendance keys (`attendance_grace_minutes`, `attendance_lateness_warning_minutes`, `attendance_correction_window_working_days`, `attendance_overtime_threshold_minutes`) → `attendance.manage` or `settings.manage`; performance keys (`performance_deadline_working_days`, `performance_alert_time`) → `performance.manage` or `settings.manage`; complaint keys → the `hr` role. A body with any key you may not change → 403. Adding a weekend day that schedules still use → 422 listing them. |
| Audit log | `audit.view` (HR, system admin) | `GET audit-logs` | Read-only. For non-HR readers, personal / free-text / financial / outcome values show as `"[hidden]"`. |
| Users | `roles.manage` (system admin) or `accounts.manage` (HR) | `GET users`, `GET users/{id}`, `POST users` (**the active CEO only**, system admin accounts only; a reset link is emailed, no password returned), `POST users/{id}/deactivate`, `/activate`, `/temporary-password` | V7: the CEO's account → only the Deputy CEO; the Deputy CEO's → only the CEO; hr / system_admin accounts → the CEO or the Deputy CEO; other employee accounts → HR; never your own (403). The last active system admin can't be deactivated (422). **Sensitive accounts never get a readable temporary password**: `temporary-password` emails a reset link (`{sent: true}`). |
| User roles | the CEO, HR (storekeeper) | `PUT users/{id}/roles` | V6: `ceo`, `deputy_ceo`, `hr`, `system_admin` only by the active CEO; nobody changes their own roles; one CEO and one Deputy CEO at a time, never together with `hr`. Every change of a protected role notifies the CEO and the Deputy CEO. |
| Roles & permissions | `roles.manage` | `GET roles`, `GET permissions`, `PUT roles/{role}/permissions` | V8: sensitive permissions, the `system_admin` role and roles the actor may grant → CEO only (403). `GET permissions` is grouped by module and not paginated: `data[] = {module, module_label, permissions[] = {id, name, label, sensitive}}`, already sorted for display; show `sensitive` permissions as CEO-only. |
| Termination requests | HR (submit), the CEO / Deputy CEO (decide) | `POST employees/{id}/terminate` (202 for protected accounts), `GET termination-requests`, `POST termination-requests/{id}/approve`, `/reject` `{note}`, `/cancel` | Show the 202 case as "waiting for approval". |

---

### 3.17 Exports and reports (Phase 10)

Show "Export" on a list when `GET exports/catalog` lists its key; an export returns exactly what that list shows you
(same scope and masking: restricted leave as "Leave", no salary columns for non-HR). `POST exports` → poll
`GET exports/{id}` until `done` (or `failed`: show `error_code`) → `download-link` → open `url`. Files live 24 hours;
50,000 rows max; 5 requests per 10 minutes (then 429); a 3rd export while 2 run waits in the queue. "Your export is
ready / failed" arrives in-app and by push only (no email, no link): open the exports page. Keys: see
`../CHANGELOG.md` (Phase 10). There is no complaint export and no audit-log export.


### 3.18 Store workbook: import, export, disputes (2026-11-23)

The company's Excel workbook (decisions SI-D1–SI-D9): sheet **"رصيد المواد"** (items) and **"حركة التسليم"**
(handovers). Storekeeper and HR (`store.import`); the import is **two steps**.

| Step | Endpoint | Notes |
|---|---|---|
| Blank template | `GET store/imports/template?template=store` | The exact headers, ready to fill. |
| Upload | `POST store/imports` multipart `file` (.xlsx only, checked by content), `update_details` (bool), `template=store` | `202 {data: {id, status}}`. Limits are settings (`store_import_max_mb` 10, `store_import_max_rows` 10,000). Above 1,000 rows the preview is built in the background: wait for the `store_import_preview_ready` notification. |
| Preview | `GET store/imports/{id}` | `status`: processing, preview_ready, applied, failed, expired. `rows[]`: `{sheet, row, status, messages[{code, params, message}], candidates?}`; status ok, skipped, error, warning, needs_choice. |
| Choices | `PATCH store/imports/{id}/choices {choices: [{sheet, row, employee_id \| department_id \| accept_suggestion: true \| skip: true}]}` | Needed for every `needs_choice` row. A letter-folded name match is only a **suggestion**: show it and let the user click to accept. |
| Confirm | `POST store/imports/{id}/confirm` | All or nothing: any `error` row → 422 and nothing written (skip it via choices first). Large files → 202, then `store_import_applied`. |

- Only the uploader sees the preview (others: 404). It expires 30 minutes after it is ready: `409 {code: "import_expired"}`.
- Re-importing never changes an existing item's stock. With `update_details` it changes descriptive fields only.
  Rows with a **رقم التسليم** (from an export) are skipped as already recorded.
- Serial-tracked items can't be handed over by import (row error); consumables open no custody.
- Imported handovers are "acknowledged on paper". Each recipient gets **one** `custody_import_summary` (a department's
  goes to its head) with a **dispute** action for 14 days: `POST custody/import-disputes {import_id,
  custody_record_ids, reason}`. HR decides (`custody.import_disputes.decide`, never the importer, never one's own):
  `GET custody/import-disputes`, `GET …/{id}`, `POST …/{id}/reject {note}`, `POST …/{id}/uphold {note, action:
  close | transfer, holder_type?, holder_id?}`. Buttons from `abilities`.
- **Export:** the Exports key `store_workbook` (xlsx; same two sheets with المسلّمة and المتبقي computed and
  رقم التسليم filled), so export → edit → re-import works.
- Custody records show `handover.handed_over_by {id, name}` and `handover.handed_over_at`.

### 3.19 Rooms and room inventory (2026-11-23)

Rooms hold **department custody** (AC, furniture, …); personal custody stays per employee (decisions RM-R1–RM-R11).
**Who sees rooms:** HR, the storekeeper, the head of the room's **exact** department, and the room's responsible person
(R11). Everyone else gets 404 or an empty list; **employees see no rooms at all**.

| Screen | Endpoints | Notes |
|---|---|---|
| Rooms | `GET rooms?department_id=&general=&is_active=&search=`, `GET rooms/{id}`; HR: `POST rooms`, `PATCH rooms/{id}` | A head may only set `responsible_employee_id` (own department's employees). General rooms (meeting room, kitchen …) belong to HR's department and need a responsible. |
| Room contents | `GET rooms/{id}/custody` → `{room, lines, personal}` | `lines`: the room's custody (item, quantity, `condition` new / used / damaged, `serial`, `notes`). `personal`: read-only, the personal custody of employees whose room this is (not counted). |
| Register without stock (HR) | `POST rooms/{id}/registrations {lines: [{item_id \| item_name, quantity, condition, serial?, notes?}]}` | A registration handover (`HO-…`, no stock movement); an unknown item name is added to the catalog at zero stock. |
| From the store | `POST handovers` (department) with `room_id` | Only a room of that department. |
| Split by condition | `POST custody/{id}/split {condition, quantity}` | HR, storekeeper. |
| Move to another room | `POST custody/{id}/transfer {room_id}` | Storekeeper (`custody.manage`). |
| Employee's room | `PATCH employees/{id} {room_id}` (HR) | `EmployeeResource.room` only for viewers who may see that room. |

**Room counts** (the paper form "استمارة جرد محتويات الغرفة"):
- HR schedules per room or department (`inventory-schedules` with `room_id`); a department schedule opens one count per room.
- The responsible fills `PUT inventory-counts/{id}/lines`. Lines open pre-filled; a mixed condition goes in
  `lines.*.conditions: [{condition, quantity}]` summing to `counted_quantity`.
- The responsible **signs** with `POST inventory-counts/{id}/submit {password}` (wrong password 422; 5 per minute).
  Differences go to HR; the reviewer is never the counter.
- **The form layout** (the company's Word form "استمارة جرد محتويات الغرفة", blank copy in `docs/templates/`): title ·
  "اسم الغرفة / او القسم" · "تاريخ الجرد" · the table ت · اسم المادة أو الغرض · العدد · الحالة · then "اسم مسؤول الغرفة",
  "التوقيع" (the electronic signature: name and time) and "التاريخ" (the signing date). Arabic, right-to-left, A4.
  الحالة is جديد / مستعمل / تالف; mixed conditions are separate rows; a serial is printed as "(S/N …)".
- **Print / Word:** `GET inventory-counts/{id}/pdf-link` and `…/docx-link` → open `url` (5 minutes). The form's layout
  on A4, mixed conditions on separate rows, the signature as name + time once signed.
- **Import:** `POST store/imports` with `template=rooms` (HR only), one sheet per room laid out like the form
  (blank: `GET store/imports/template?template=rooms`). The room is matched exactly; otherwise choose it with
  `{sheet: "3", room_id}`. Rooms are never created by import. **Export:** key `room_inventory` (one sheet per room you see;
  filters `room_id`, `department_id`).

### 3.20 Incoming and outgoing correspondence (الصادر والوارد) (2026-11-23)

Numbers `IN-YYYY-NNNN` / `OUT-YYYY-NNNN` (gapless per year and direction). Records are never deleted.

| Who | Can |
|---|---|
| HR (`correspondence.manage`) | register, edit, assign / unassign, reopen, everything below |
| CEO, Deputy | read every letter (no editing) |
| Assignees | read their letters; set status `in_progress` / `closed`, comment, attach |
| Anyone a **confidential** letter concerns | **nothing**: 404 everywhere (list, search, export, files, dashboard), even HR, the CEO or the Deputy |

- `GET correspondence?direction=&status=&assigned=me&q=&year=&overdue=1`, `GET correspondence/{id}`,
  `POST correspondence {direction, letter_date (≤ today), counterparty, subject, summary?, is_confidential, due_on?,
  external_reference?, in_reply_to_id?, concerns: [employee_id]}`, `PATCH correspondence/{id}`,
  `POST …/{id}/assign|unassign {user_ids}`, `POST …/{id}/status {status}`, `POST …/{id}/comments {body}`,
  `POST …/{id}/attachments` (PDF / JPG / PNG, 10 MB, 10 per letter), `GET …/{id}/attachments/{a}/link` → open `url`.
- Statuses: registered → assigned → in_progress → closed. A closed letter is read-only until HR reopens it
  (`status: in_progress`). Buttons from `abilities` (update, assign, set_status, reopen, comment, attach).
- `in_reply_to` / `replies` appear only for letters you can see. `concerns` is shown to HR only.
- Confidential letters' notifications are generic (no subject). Assignees are reminded the working day before `due_on`;
  HR gets overdue notices. **Dashboard:** `letters_overdue` (HR) = `correspondence?overdue=1`. **Export:** key
  `correspondence` (HR, CEO, Deputy).

### 3.21 Training (2026-11-23)

One record per training (no course catalog). **The employee submits their own**; HR verifies.

| Who | Can |
|---|---|
| Employee | `POST trainings` (multipart: `course_name`, `provider`, `starts_on`, `ends_on`, `hours` 0.5–500, `certificate?` PDF / JPG / PNG ≤ 10 MB) for themselves; withdraw while under review |
| HR (`training.manage`) | add one for an employee (`employee_id`; it still starts under review), approve, reject with a reason |
| Department head | read its exact department's trainings (no submitting, no deciding) |
| CEO, Deputy | read everyone's, read-only |

- `GET trainings`, `GET trainings/{id}`, `POST trainings/{id}/approve`, `POST trainings/{id}/reject {reason}`,
  `POST trainings/{id}/withdraw`, `GET trainings/{id}/certificate-link` → open `url` (5 minutes).
- Statuses: under_review ("under review"), approved, rejected, withdrawn. A rejected record can't be edited; submit a
  new one. An HR member's own training is decided by another HR member (the CEO / Deputy only if none).
- On approval the certificate is archived in the employee file as a document of type `training_certificate`.
- Errors: deciding without the right → 403; an already decided or withdrawn record → 409; not visible → 404.
- Notifications: `training_submitted` (HR), `training_approved`, `training_rejected` (with the reason).

### 3.22 Recruitment (2026-11-23)

Candidates have **no system accounts**. HR manages (`recruitment.manage`); the head of the **exact** hiring department
sees that department's candidates (no phone, email or rejection note) and their interview notes. Everyone else: 404.

- `GET candidates?search=&department_id=&stage=`, `GET candidates/{id}`; HR: `POST candidates {full_name, phone?,
  email?, department_id, job_title_id?, source: referral | advert | other}`, `PATCH candidates/{id}`.
- Stages (HR only): `POST candidates/{id}/stage {stage, interview_at?, rejection_reason?, rejection_note?}`:
  new → interview (needs `interview_at`, not in the past; may be rescheduled) → accepted / rejected; accepted →
  rejected; rejected is final. Rejecting needs `rejection_reason` (qualifications, experience, salary_expectation,
  position_filled, withdrew, other) and an optional note.
- Notes: `GET/POST candidates/{id}/notes {kind: interview | general, body}`: the head reads and adds **interview** notes
  only; general notes are HR's.
- CV (HR uploads; PDF only, ≤ 10 MB): `POST candidates/{id}/cv` (multipart `cv`); download via
  `GET candidates/{id}/cv-link` → open `url` (5 minutes; served as `cv.pdf`).
- Convert (HR, an accepted candidate, once): `POST candidates/{id}/convert` with the `POST employees` fields the
  candidate doesn't already provide → `201 {data: {employee_id, account}}` (show the temporary password once, as for a
  new employee). The candidate becomes read-only; nothing onboarding-related starts.
- 6 months after rejection the name, contacts, CV and notes are deleted; only an anonymous record remains.
- Buttons from `abilities`. Notifications: `recruitment_candidate_new`, `recruitment_interview_scheduled` (the head),
  `recruitment_notes_added` (HR); push is always generic.

### 3.23 HR go-live imports: employees, opening balances, contracts (2026-11-24)

For loading the company's existing data once, before go-live. HR only: `hr_imports.manage` (a sensitive permission,
granted or removed by the CEO only). Same two-step pattern as the store workbook (§3.18).

| Step | Call | Notes |
|---|---|---|
| Blank workbook | `GET hr-imports/{kind}/template` | `kind` = `employees` \| `opening-balances` \| `contracts`. One sheet (الموظفون / الأرصدة الافتتاحية / العقود) with the Arabic header row the reader expects. Download it, never cache it. |
| Upload | `POST hr-imports/{kind}` multipart `file` (+ `as_of` Y-m-d, required for `opening-balances`) | 202 with the import. A small file is `preview_ready` at once; a large one is `processing`, then ready. An .xlsx only (checked by content), within the store import's size and row limits; 422 on `file` otherwise. |
| Preview | `GET hr-imports/{id}` | `status`, `summary` (counts), `rows[]`: `{row, status, errors[{code, params, message}], conflict, choice, values}`. Row `status`: `ok` \| `error` \| `needs_choice` \| `skipped`. The preview expires 30 minutes after it is ready. |
| Choices | `PATCH hr-imports/{id}/choices` `{choices: [{row, action: skip \| update}]}` | `skip` fits any row; `update` only a row whose `conflict.updatable` is true (an existing employee number: it updates that employee). Returns the rebuilt preview. |
| Confirm | `POST hr-imports/{id}/confirm` | All or nothing: a row in `error` or still `needs_choice` → 422 (`errors` keyed `rows.<n>`), nothing written. 409 `code`: `import_expired` (upload again), `import_not_ready`, `import_already_applied`. |

- Only the uploader sees an import (anyone else, or an uploader who lost the permission: 404, as an unknown id).
- Cells: department by its code, job title by its Arabic name, leave type by its Arabic name, gender / employment and
  contract types by their codes (`male`, `permanent`, `fixed_term`, …), the department-head column نعم / لا, dates
  Y-m-d. A formula imports its computed value; a formula without one, or text starting with = + - @, is a row error.
- Employees: a new number creates the employee; an existing number needs a choice (`skip` or `update`); a row that only
  repeats the stored employee is `skipped` by itself. A login account is created only when the row has **بريد الحساب**
  (the account email). The department-head column makes the employee head of a department without one; a department
  that already has a head needs a choice (`skip` keeps the head).
- Opening balances: `as_of` is the go-live date the balances are as of; it may be in the future (go-live planned
  ahead) but not before an employee's hire date. One row = one active employee and one leave type with a balance;
  **الرصيد المستحق** (entitled) is required, **الرصيد المرحّل** (carried over) optional; both ≥ 0 with at most 2
  decimals. They are stored as ONE opening balance (entitled + carried over) for as_of's year. A type already opened for
  that year needs a choice: `skip` only (correct it later with a balance adjustment). The same employee and type twice
  in the file is an error on both rows.
- **Temporary passwords:** the confirm answer's `data.accounts` = `[{employee_number, email, temporary_password}]`, one
  entry per NEW account. This is the only time they exist in readable form: show them to HR once (e.g. a dialog to copy
  or print), never store them (no state cache, local storage, logs or analytics), and never fetch them again: neither
  `GET hr-imports/{id}` nor any other call returns them. Each account must change its password at first sign-in.
- Show `errors[].message` as given (request language); label statuses and kinds from `GET labels`
  (`hr_import_row_status`, `hr_import_status`, `hr_import_kind`, `hr_import_choice`).

## 4. Notifications

### 4.1 In-app

| Endpoint | Use |
|---|---|
| `GET notifications?unread=1` | List (newest first, paginated). Item: `{id, kind, title, body, subject_type, subject_id, url_path, read_at, created_at}`; texts are already in the user's language. |
| `GET notifications/unread-count` | Badge (poll, or refresh on push). |
| `POST notifications/{id}/read` | When opened (404 if not mine). |
| `POST notifications/read-all` | "Mark all as read". |

Notifications are also emailed with a button to `{FRONTEND_URL}{url_path}`, so every `url_path` below must be a
working route in hr-front.

### 4.2 Deep links (`url_path` → screen)

| `url_path` | Screen |
|---|---|
| `/requests/leave_request/{id}` | Leave request detail |
| `/requests/administrative_need/{id}` | Administrative need detail |
| `/requests/fingerprint_correction/{id}` | Fingerprint correction detail |
| `/requests/item_request/{id}` | Item request detail (generic approval notifications) |
| `/requests/memo/{id}` | Memo detail |
| `/fault-reports/{id}` | Fault report detail |
| `/attendance/{employeeId}?date=Y-m-d` | The employee's attendance on that day (e.g. lateness warning) |
| `/store/requests/{id}` | Item request detail (store notifications; same screen as `/requests/item_request/{id}`) |
| `/store/imports/{id}` | Store import preview / result (uploader) |
| `/custody/imported/{importId}` | Custody imported in my name, with the **Dispute** action (14 days) |
| `/custody/import-disputes/{id}` | Import dispute detail (HR decides) |
| `/correspondence/{id}` | Letter detail (confidential: generic text; the screen loads the details) |
| `/store/handovers/{id}` | Handover record |
| `/store/items/{id}` | Store item (e.g. stock below minimum) |
| `/custody/employees/{employeeId}` | An employee's custody |
| `/custody/departments/{departmentId}` | A department's custody |
| `/custody/counts/{id}` | Inventory count |
| `/complaints/{id}` | Complaint detail |
| `/evaluations/{id}` | Evaluation form |
| `/performance` | Evaluations home (month-end alert / reminders) |
| `/performance/cycles/{id}` | Cycle monitor |
| `/department-reports?cycle_id={id}` | Department reports of that cycle |
| `/thank-you-letters/{id}` | Thank-you letter |
| `/warnings/{id}` | Warning case |
| `/circulars/{id}` | Circular |
| `/contract-renewals/{id}` | Renewal case (HR / Administration) |
| `/profile/contracts` | My contracts (renewal outcome for the employee) |
| `/issues/{id}` | Issue |
| `/users/{id}` | User account (protected role changed) |
| `/termination-requests` | Termination requests list (protected-account terminations waiting for the CEO / Deputy CEO) |

`subject_type` uses the same names: leave_request, administrative_need, fingerprint_correction, item_request, memo,
fault_report, handover, store_item, custody_record, inventory_count, complaint, employee_evaluation, performance_cycle,
department_report, thank_you_letter, warning, circular, contract_renewal_case, issue.

### 4.3 Web Push

1. `GET push/vapid-public-key` → `{enabled, public_key}`. If `enabled` is false (`public_key` null), hide the push toggle.
2. Register a service worker; `registration.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: public_key})`
   (convert the base64url key to a `Uint8Array`).
3. `POST push-subscriptions` with `subscription.toJSON()`. Idempotent; an endpoint already registered moves to the
   current user.
4. On logout or when the user turns push off: `DELETE push-subscriptions` (removes only this user's subscription), then
   `subscription.unsubscribe()`.

Push payload (JSON): `{id, kind, title, body, url_path}`. In the service worker show `title`/`body` and on click open
`{FRONTEND_URL}{url_path}`. Complaint, warning and evaluation notifications arrive with **`kind: "confidential"`** and a
generic title/body (nothing private on a lock screen): show them as they are, the app shows the details after login.

---

**Phase 10:** only real browser push services are accepted (422 otherwise). **iPhone / iPad:** Web Push works only when
the site is added to the Home Screen (installable site: web app manifest + service worker, iOS 16.4+), and the
permission prompt must come from a user tap. Confidential kinds (complaints, warnings, evaluations, contract renewals)
use generic lock-screen texts and generic emails with the "Open" button.


## 5. Gotchas

### 5.1 Almost nothing is deleted

Records are deactivated (`is_active: false`), withdrawn, cancelled, revoked, voided or closed instead. Complaints can
never be deleted. The only `DELETE` endpoints:

| `DELETE` | Note |
|---|---|
| `contracts/{id}` | Soft delete (`contracts.manage`) |
| `documents/{id}` | Soft delete; `POST documents/{id}/restore` |
| `holidays/{id}` | |
| `job-titles/{id}` | Only while unused (else 422 → deactivate) |
| `leave-entitlements/{id}` | Entitlement override |
| `push-subscriptions` | This browser's subscription |
| `schedule-assignments/{id}` | |
| `schedule-overrides/{id}` | |
| `schedules/{id}` | Blocked while used |

### 5.2 404 vs 403

- **404** = doesn't exist **or you may not know it exists**. Always for complaints, evaluations, year summaries,
  request history and complaint access logs. Show "not found", never "forbidden".
- **403** = you can see it (or the screen) but may not do this action, or you lack the permission for a whole area.
  Other modules (leave, memos, circulars, issues, renewals, …) answer 403 for records you can't see.
- Authorization is checked **before** validation: a user who may not act gets 403/404 even for an invalid body.

- **Phase 10:** signed links that may no longer be used: see §1.6. `GET users/{id}` answers 404 to anyone not allowed to
  view that account. A reset request a seat holder may not know about is invisible (404) to them.


### 5.3 Status labels

| Area | Values |
|---|---|
| Approval instance | pending, approved, rejected, cancelled, completed |
| Approval step | waiting, pending (current), approved, rejected, skipped |
| Leave request | pending, approved, rejected, cancelled, completed |
| Administrative need | pending, rejected, cancelled, completed |
| Fingerprint correction | pending, approved, rejected, cancelled |
| Item request | pending, approved, rejected, cancelled, partially_handed_over, handed_over, closed |
| Fault report | open, in_progress, resolved, closed_not_fault |
| Custody | open, returned, written_off, transferred |
| Inventory count | open, submitted, reviewed |
| Complaint | open, in_progress, closed (levels: normal, confidential, very_confidential, ceo_accused; channels: department_manager, hr, ceo, deputy_ceo) |
| Termination request | pending, approved, rejected, cancelled |
| Evaluation | draft, submitted, acknowledged, excluded |
| Thank-you letter | draft, issued, cancelled |
| Warning | recommended, recorded, awaiting_proposal, proposed, approved, rejected, informed, dismissed (`under_review` outside the full view) |
| Contract renewal | awaiting_recommendation, awaiting_decision, decided, informed, cancelled |
| Memo / issue | pending, converted, rejected, cancelled / open, in_progress, resolved, closed |
| Attendance day | present, absent, incomplete, on_leave, holiday, weekend, not_scheduled |

The API returns these codes, not translated labels (except where a `*_label` / `name` field exists): keep an
ar/en label map in the frontend.

### 5.4 Numbering formats

`PREFIX-YYYY-NNNN`, restarting each year (e.g. `HO-2026-0001`). **Exception:** complaints use a random reference `CMP-XXXX-XXXX` (security audit H-19: no order or volume can be read from it).

| Prefix | Document |
|---|---|
| `HO` | Handover record |
| `CMP` | Complaint (random: `CMP-XXXX-XXXX`) |
| `IR` | Item request (Phase 10, G-36) |
| `TL` | Thank-you letter |
| `WR` | Warning |
| `CR` | Circular |
| `MM` | Memo |
| `IS` | Issue |
| `CL` | Contract renewal / non-renewal letter |

### 5.5 Arabic / RTL

- Arabic is the default language: build the layout RTL-first (`dir="rtl"`), switch to LTR for `en`.
- Send `Accept-Language` on every call so `message`, `errors` and labels match the UI language.
- Names: employees have `full_name_ar` / `full_name_en` (English may be null → fall back to Arabic); many resources
  already return a `name` in the request language.
- Numbers, dates and times: format in the UI's locale; send dates as `Y-m-d` and times as `H:i` (Western digits).

### 5.6 Other tips

- Re-fetch `auth/me` after role changes and on app start; managed departments can change at any time.
- "On behalf" submissions (leave, needs, corrections, item requests, memos) skip the manager step: show the
  `employee_id` picker only to managers (`managed_department_ids`), listing their subtree's employees.
- Leave: always call `POST leave-requests/quote` before submitting; it returns the exact 422 the submission would.
- Lists are scoped server-side: never filter for security on the client, only for convenience.

## 6. Coverage checklist (what the frontend must handle)

Taken from the backend code; tick each item when hr-front handles it.

### 6.1 Routes the backend links to (emails and notifications)

Every notification carries a `url_path`; emails link to `{FRONTEND_URL}{url_path}`. Each must open a working screen.

- [ ] `/reset-password?token=…&email=…` (password-reset email; `FRONTEND_PASSWORD_RESET_PATH`)
- [ ] `/auth/confirm-email?token=…` (email-change confirmation; `HR_CONFIRM_EMAIL_PATH`)
- [ ] `/requests/{type}/{id}`: `type` = the request's morph name (`leave_request`, `administrative_need`, `fingerprint_correction`, …; see the morph map in `AppServiceProvider`)
- [ ] `/attendance/{employeeId}?date=Y-m-d`
- [ ] `/attendance/devices/{id}`
- [ ] `/store/requests/{id}` · `/store/handovers/{id}` · `/store/items/{id}`
- [ ] `/custody/employees/{employeeId}` · `/custody/departments/{departmentId}` · `/custody/counts/{id}`
- [ ] `/complaints/{id}`
- [ ] `/evaluations/{id}` · `/evaluations?cycle_id=` · `/performance/cycles/{id}`
- [ ] `/department-reports/{id}` · `/department-reports?cycle_id=`
- [ ] `/contract-renewals/{id}` · `/contract-renewals?status=awaiting_decision` · `/profile/contracts`
- [ ] `/circulars/{id}` · `/issues/{id}` · `/fault-reports/{id}`
- [ ] `/clearances/{id}`
- [ ] `/users/{id}` · `/roles` · `/password-reset-requests` · `/termination-requests`
- [ ] `/exports` · `/profile`
- [ ] Confidential kinds (complaints, warnings, evaluations, renewals) arrive with a generic text: open the link, the screen loads the details.

### Paths hr-front doesn't route yet (from hr-front's launch readiness check, 2026-11-23)

Our `url_path`s stay as they are (owner): an **emailed** link opens the raw path, so each needs a route or an alias in
hr-front. 19 of the 30 paths:

| Our path | Today in hr-front | Needed |
|---|---|---|
| `/requests/{type}/{id}` | `/requests/$requestId` (one segment) | route with the type segment |
| `/attendance/{employeeId}?date=` | `/attendance` | route (employee + day) |
| `/attendance/devices/{id}` | inside `/attendance-admin` | detail route |
| `/complaints/{id}` | list only | detail route |
| `/evaluations/{id}` | list only | detail route |
| `/evaluations?cycle_id=` | `cycle_id` not read | read the filter |
| `/performance/cycles/{id}` | none | route |
| `/department-reports/{id}` | `/reports` | alias + detail |
| `/department-reports?cycle_id=` | `/reports` | alias + filter |
| `/contract-renewals/{id}` | list only | detail route |
| `/profile/contracts` | `/contracts` | alias |
| `/circulars/{id}` | list only | detail route |
| `/issues/{id}` | no issues screen | screen |
| `/clearances/{id}` | no clearances screen | screen |
| `/users/{id}` | `/admin/users` | alias |
| `/roles` | `/admin/roles` | alias |
| `/password-reset-requests` | `/password-resets` | alias |
| `/exports` | no exports screen | screen |
| `/profile` | `/employees/me` | alias |

### 6.2 Special responses the UI must handle

- [ ] **401** → refresh once (`POST auth/refresh`), retry; if refresh fails → login. Always JSON.
- [ ] **403 `password_change_required`** → forced change-password screen (only `auth/me`, `change-password`, `logout(-all)`, `refresh` work).
- [ ] **403 `account_disabled`** → log out.
- [ ] **403 `signed_link_unusable`** (export files, handover prints) → ask the app for a new link.
- [ ] **404 = "not found or not visible to you"** → show "not found", never "forbidden" (complaints, evaluations, year summaries, request history, access logs, hidden records).
- [ ] **404 on a signed file link** (documents, attachments, photos, contract files, complaint attachments, letter PDFs) → new link.
- [ ] **422** `{message, errors}` → field errors; pseudo-fields (`balance`, `status`, `roles`, `scope`, …) as an alert; `code: no_working_day` (calendar); `documents.system_type_locked` (archived system documents can't be deleted).
- [ ] **202 pending** (show "waiting for approval", who approves):
  - [ ] `POST users/{id}/temporary-password` for an account without email (reset request)
  - [ ] a first email on a used account
  - [ ] `POST employees/{id}/terminate` for HR, system admin, CEO, Deputy
  - [ ] schedule overrides: create / edit (`changes_pending`) / delete (`deletion_pending`) touching past or started days
  - [ ] `POST exports` (always queued: poll `GET exports/{id}`)
- [ ] **409** `GET exports/{id}/download-link` while the export is not `done` (or has expired): show its status.
- [ ] **429** → "try again later": login (5 failed per account, 30 failed per IP, per minute), refresh / logout (30 / min), forgot / reset / confirm-email (6 / min), `employees/options` (60 / min), complaints (10 filings / hour, 30 messages or attachments / hour).
- [ ] `auth/me.security_notice` present → show it until the password is changed (it can't be dismissed).

### 6.3 Per account type (see `FRONTEND_HANDOFF.md`)

Show buttons from `abilities` on each record, never from roles.

- [ ] **Employee:** dashboard · my attendance + corrections · my leave + balances · my requests (feed) · my documents and contracts · my custody · my evaluations (acknowledge, comment) · my letters · circulars (acknowledge) · complaints (file, follow) · memos · fault reports · notifications · my profile (`me/photo`, `me/profile`).
- [ ] **Department head:** + approvals inbox · team attendance (`attendance/department` range, status) · leave calendar · team evaluations + department report · warning recommendations · team custody / counts · delegations · `approvals/pending?overdue=1`.
- [ ] **HR:** + employees admin (create with contract, terminate) · contracts (`GET contracts`) · organization · schedules, holidays, overrides (approve / reject / withdraw) · attendance admin (imports, unmatched, devices, quarantine release / void) · leave admin · store and custody admin · warnings and renewals (prepare) · thank-you drafts · circulars · clearances · exports and reports · settings · audit log · reset requests.
- [ ] **CEO:** dashboard · employees + attendance (read) · very confidential complaints + delegations · thank-you approvals · decisions about the Deputy · protected terminations · account roles (read-only account view) · reset approvals · pending devices / overrides to approve.
- [ ] **Deputy CEO:** dashboard · warning + renewal decisions (case salary) · evaluation monitor · complaints against the CEO · complaint counts + access-log oversight (filters, summary) · protected terminations · reset approvals · pending devices / overrides to approve.
- [ ] **System admin:** settings · ordinary permissions · audit log (values hidden). No "my …" screens (`employee: null`).
- [ ] **Storekeeper:** store catalog + stock · requests ready to hand over · handovers · custody records and returns.

### 6.4 Files

- [ ] Uploads: `pdf, jpg, jpeg, png`, max **10 MB** (documents, contract files, request / leave / circular / memo / complaint attachments, handover scans; memos up to 5 files).
- [ ] Photos: `jpg, jpeg, png`, max **2 MB**, must be a real image (`employees/{id}/photo`, `me/photo`).
- [ ] Attendance import: ZKTeco attlog or CSV, max **5 MB**.
- [ ] Downloads: always ask for a signed link (`…/download`, `…/download-link`, `…/pdf-link`, `print-link`) and open the returned `url` (5 minutes, bound to you); never build file URLs; never cache them.
- [ ] Print views: handover print via `GET handovers/{id}/print-link` → open `url` in a new tab.
- [ ] Exports: `xlsx` or `pdf` from `exports/{id}/download-link`.

### 6.5 Settings the frontend depends on

- [ ] Time zone **Asia/Baghdad** (`APP_TIMEZONE`): dates are `Y-m-d`, date-times ISO 8601; don't convert work days.
- [ ] Language: send `Accept-Language: ar` (default) or `en`; `PATCH auth/me/locale` saves the user's choice for emails / notifications.
- [ ] Web Push: `GET push/vapid-public-key` → `{enabled, public_key}`; hide push when `enabled` is false; iPhone: only from the Home Screen (manifest + service worker).
- [ ] Same site for the frontend and the API in production (the refresh cookie is `SameSite=Strict`); keep the access token in memory only.
- [ ] Every `/api/*` answer is JSON; still send `Accept: application/json`.
