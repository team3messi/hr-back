# hr-back API guide

How to use the hr-back API: conventions, authentication, errors, the screens of each module and the flows that
connect them. It is written for the hr-front team and any other client.

**The contract is [`openapi.json`](openapi.json)** (OpenAPI 3.1, every endpoint, request body, response shape and
status). Open it in Swagger Editor or Postman, generate a typed client from it (e.g. openapi-typescript), or use the live page `/docs/swagger` on a non-production backend. This guide
explains behaviour the schema cannot express. API changes are listed in [`../CHANGELOG.md`](../CHANGELOG.md); the
per-account-type menus and `abilities` tables are in [`FRONTEND_HANDOFF.md`](FRONTEND_HANDOFF.md).

Paths below are relative to `/api/v1`.

## Contents

1. [Conventions](#1-conventions)
2. [Authentication](#2-authentication)
3. [Errors](#3-errors)
4. [Roles, permissions and visibility](#4-roles-permissions-and-visibility)
5. [Files](#5-files)
6. [Screens by module](#6-screens-by-module)
7. [Exports](#7-exports)
8. [Imports: HR go-live data and the store workbook](#8-imports-hr-go-live-data-and-the-store-workbook)
9. [Notifications and Web Push](#9-notifications-and-web-push)
10. [Client checklist](#10-client-checklist)

---

## 1. Conventions

### 1.1 Base URL and headers

| Item | Value |
|---|---|
| Base URL | `{API_HOST}/api/v1` |
| Authentication | `Authorization: Bearer <access token>` |
| Language | `Accept-Language: ar` or `en`. **Without the header the API answers in English** (decision V28). hr-front sends `ar` on every request. |
| Accept | `Accept: application/json` (every `/api/*` answer is JSON in any case) |
| Body | JSON, except uploads (`multipart/form-data`, see 5.2) |
| Credentials | Send cookies on every `auth/*` call: `fetch(..., { credentials: 'include' })` / axios `withCredentials: true` |
| Same site | The client and the API must be on the same site (e.g. `hr.company.com` + `hr-api.company.com`; development: `localhost:5173` proxying `/api/v1` to `localhost:8000`) because the refresh cookie is `SameSite=Strict`. |

### 1.2 Language (decision V28)

- Messages, validation errors, labels and the `name` fields of resources follow the request's `Accept-Language`.
- Emails, in-app and push notifications follow each **recipient's** saved language (`PATCH auth/me/locale`; sign-in
  also saves it from `Accept-Language`). Arabic is used when the user has not chosen.
- PDF and Word documents are always Arabic.
- JSON is sent with unescaped Unicode (Arabic is readable in the raw body).

### 1.3 Response shapes

- A single record: `{"data": {...}}`. A list: `{"data": [...], "links": {...}, "meta": {...}}`.
- **Exception (decision V34):** a single department report (`GET department-reports/{id}`) is answered without the
  `data` wrapper, because the report has its own `data` field.
- A key that the viewer may not see is **absent**, not `null` (salary, restricted leave reasons). Treat a missing key
  as "not shown", never as zero or empty.
- Summaries next to ids: list and detail responses carry small summaries beside `*_id` fields, e.g.
  `employee {id, name, employee_number, department {id, name}}`, `created_by {id, name}`, `item {id, code, name}`. A
  summary of something the viewer may not open is `null`.

### 1.4 Pagination

Most lists take `?page=&per_page=` (default 15, maximum 100) and answer the standard shape:
`{data: [...], links: {first, last, prev, next}, meta: {current_page, from, last_page, links, path, per_page, to, total}}`.

Exceptions:
- Cursor pagination (follow `links.next` / pass `meta.next_cursor` as `cursor`; no `total`, don't show counts):
  `GET employees/{id}/request-history`, `GET requests/feed`.
- Not paginated (bounded): `departments/tree`, `calendar/working-days` (≤ 366 days), `employees/{id}/attendance`
  (≤ 93 days), `leave-calendar` (≤ 93 days), `employees/{id}/attendance/punches`, `evaluation-criteria`,
  `permissions` (grouped by module), `labels`.

### 1.5 Dates, times, time zone

- The company time zone is **Asia/Baghdad**; all business dates are local.
- Dates `Y-m-d`; times of day `H:i` (Western digits); timestamps ISO 8601 with offset
  (`2026-11-20T09:15:00+03:00`).
- Weekend (Friday by default) and holidays are settings. Never hardcode them: use
  `GET calendar/working-days?from=&to=`.

### 1.6 Identifiers and numbers

- Record ids are UUID v7 strings. The API accepts them in any letter case.
- Business documents carry a number `PREFIX-YYYY-NNNN`, gapless and restarting each year:

| Prefix | Document |
|---|---|
| `HO` | Handover record |
| `IR` | Item request |
| `TL` | Thank-you letter |
| `WR` | Warning |
| `CR` | Circular |
| `MM` | Memo |
| `IS` | Issue |
| `CL` | Contract renewal / non-renewal letter |
| `IN` / `OUT` | Incoming / outgoing correspondence (per direction) |
| `CMP` | Complaint: a **random** reference `CMP-XXXX-XXXX` (no order or volume can be read from it) |

### 1.7 `abilities`: which buttons to show

Show action buttons from the record's `abilities` object (on detail responses and list rows), never from role names.
Each flag is computed from the same rule the endpoint applies, for this viewer and this record now (decision F3). A
flag never depends on the body you would send (a body error is still a 422). Idempotent repeats (acknowledge again,
activate an active account) keep the flag `true`. A record you may not see is never returned, so it has no flags. The
API re-checks everything; a disabled button is a convenience only. Per-resource tables: `FRONTEND_HANDOFF.md`.

### 1.8 Labels: never show a code (decision V32)

Every code the API returns (status, kind, level, type, condition, unit, request type, role, permission, module, audit
action …) has a phrase in `GET labels`:

```json
{"data": {"leave_request_status": {"pending": "قيد الانتظار", "approved": "موافق عليه"}, "roles": {"hr": "..."}}}
```

Load it once per language after sign-in and cache it (it changes only with a deploy; the body is the same for every
user). Look every code up there and never show a raw code. The group is usually the field name in snake_case
(`leave_request_status`, `store_unit`, `audit_action`, `hr_import_row_status`); `roles`, `permissions` and `modules`
(the permission prefix) are groups too, and codes with dots keep them (`permissions["employees.view_all"]`). Fields
that already carry text (`status_label`, `unit_label`, `grade_label`, `name`) are shown as sent.

### 1.9 Almost nothing is deleted

Records are deactivated (`is_active: false`), withdrawn, cancelled, revoked, voided or closed instead. Complaints,
correspondence, clearance records and the audit log can never be deleted. The only `DELETE` endpoints:

| `DELETE` | Note |
|---|---|
| `contracts/{id}` | Soft delete (`contracts.manage`) |
| `documents/{id}` | Soft delete; `POST documents/{id}/restore`. System documents (archived letters, certificates) can't be deleted (422 `documents.system_type_locked`) |
| `holidays/{id}` | |
| `job-titles/{id}` | Only while unused (else 422: offer `is_active: false`) |
| `leave-entitlements/{id}` | Entitlement override |
| `push-subscriptions` | This browser's subscription |
| `schedule-assignments/{id}` | |
| `schedule-overrides/{id}` | May need a second person (202, see 6.5) |
| `schedules/{id}` | Blocked while in use |

### 1.10 Arabic and right-to-left

- Build the layout RTL-first (`dir="rtl"`), switch to LTR for `en`.
- Employees have `full_name_ar` and `full_name_en` (English may be `null`: fall back to Arabic); most resources
  already return a `name` in the request language.
- Format numbers, dates and times in the UI's locale; send them as `Y-m-d` / `H:i` with Western digits.

---

## 2. Authentication

Short-lived access token in memory, rotating refresh token in an HttpOnly cookie.

| Step | Endpoint | Notes |
|---|---|---|
| Sign in | `POST auth/login` `{login, password}` | `login` = email **or** employee number. `200 {data: {token, token_type: "Bearer", expires_in: 900, user}}` and the cookie `hr_refresh_token` (HttpOnly, Secure, SameSite=Strict, Path=`/api/v1/auth`). Keep the token **in memory** only (JS never sees the cookie). Any failure answers the same generic 422 on `login`. |
| Who am I | `GET auth/me` | `{id, name, email, locale, must_change_password, last_login_at, roles[], permissions[], employee: {id, employee_number, full_name_ar, full_name_en, department{id,name}, job_title{id,name}} \| null, managed_department_ids[]}` and, when present, `security_notice`. Call after sign-in, after refresh and on app start; drive the menu from it (section 4). |
| Refresh | `POST auth/refresh` (no body, **no Bearer**, credentials included) | Same body as sign-in plus a **new** cookie (rotation: the old value is dead). `401` (cookie cleared) → sign-in page. Keep **one refresh in flight** and queue other calls. A second tab refreshing within 30 s gets `401` without being signed out: retry. |
| Expiry | — | The access token lives `expires_in` seconds (15 minutes). Refresh shortly before expiry or on the first `401`, then **retry the failed call once**. |
| Session limits | — | A refresh token unused for 30 days expires; a session ends 90 days after the password sign-in that started it, however often it is used. |
| Sign out | `POST auth/logout` (Bearer optional, credentials included) | Works with an expired token (cookie only). `401` = already signed out. Call `DELETE push-subscriptions` first if push is on. |
| Sign out everywhere | `POST auth/logout-all` | |
| Change password | `POST auth/change-password` `{current_password, password, password_confirmation}` | Answers a **sign-in-shaped body and a new cookie**: replace the stored token. Every other device is signed out. Password: at least 8 characters, letters and numbers. |
| `must_change_password` | **Deprecated (V36): always `false`.** | No forced change-password step exists any more; new accounts work at once with the password they were given. Keep reading the field if you like, but never block on it. |
| Forgot password | `POST auth/forgot-password` `{email}` | **Email on** (`MAIL_ENABLED=true`): always the same `200` (no account enumeration). **Email off** (the default, V37): always the same `422` on `email` asking the user to contact HR. |
| HR reset | `POST users/{id}/temporary-password` | A brand-new account (never signed in): `200` with a one-time password shown once. A used ordinary account: email on → a reset link is emailed (`200 {sent: true}`); email off or no email → `202` two-person request (the CEO / Deputy CEO approves, then the one-time password is shown once). A sensitive account (HR, CEO, Deputy, system admin) with email off → `422` (`identity.sensitive_reset_on_server`): the operator resets it on the server (`php artisan identity:reset-password`). All audited. |
| Reset link | The email links to `{FRONTEND_URL}/reset-password?token=…&email=…` | The page calls `POST auth/reset-password` `{token, email, password, password_confirmation}`; a bad or expired token → `422` on `email`. Signs out every device. |
| Email change | The new address receives `{FRONTEND_URL}/auth/confirm-email?token=…` | The page calls `POST auth/confirm-email`; answers `{data: {code, email_masked}, message}`. The address changes only once confirmed. |
| Language | `PATCH auth/me/locale` `{locale: ar\|en}` | Language of this user's emails and notifications. |
| Disabled account | any call | `403 {code: "account_disabled"}` → sign out. |
| Security notice | `auth/me.security_notice` | Show it until the password is changed; it can't be dismissed. |

---

## 3. Errors

Every error is JSON with a `message` in the request language (exceptions noted below). Some carry a machine-readable
`code`; validation errors carry `errors`. Branch on the status and the `code`, never on the message text.

| Status | Meaning | Client action |
|---|---|---|
| 200 / 201 | Done / created | |
| 202 | Accepted: queued, or waiting for a second person's approval | Show the pending state (see list below) |
| 204 | Done, no body | |
| 401 | Not signed in, or the token expired | Refresh once and retry; if the refresh fails, go to sign-in |
| 403 | You may see this (or the area) but may not do this action | "Not allowed" message; hide the button next time. Codes below |
| 404 | Not found **or not visible to you** | Show "not found", never "forbidden" |
| 409 | The record's state conflicts with the request (already decided, expired, not ready) | Reload and show the current state |
| 410 | The file has expired | Request a new export |
| 422 | Validation or business-rule failure | Field errors next to fields; pseudo-fields as an alert |
| 429 | Rate limit | "Try again later"; respect `Retry-After` |

### 3.1 Success bodies (briefly)

```json
// 200 GET leave-requests/{id}
{"data": {"id": "019a…", "status": "pending", "starts_on": "2026-12-01", "…": "…", "abilities": {"withdraw": true, "cancel": false}}}

// 201 POST leave-requests
{"data": {"id": "019a…", "status": "pending", "…": "…"}}

// 202 POST exports (xlsx / pdf)
{"data": {"id": "019a…", "status": "queued"}}

// 202 PATCH schedule-overrides/{id} on an applied override
{"data": {"id": "019a…", "changes_pending": true, "pending_changes": {"…": "…"}, "…": "the fields that still apply"}}
```

202 cases to show as "waiting":
- `POST exports` with `xlsx` / `pdf` (always queued: poll `GET exports/{id}`).
- `POST hr-imports/{kind}` and `POST store/imports` while a large file is processed (`status: processing`); a large
  store import confirm.
- `POST employees/{id}/terminate` for an HR member, a system admin, the CEO or the Deputy CEO (decision V19).
- `POST users/{id}/temporary-password` for an account without email (a reset request), and a first email on a used
  account.
- Schedule overrides: create / edit (`changes_pending`) / delete (`deletion_pending`) touching past or started days.

### 3.2 401 Unauthenticated

```json
{"message": "Unauthenticated."}
```

Returned on every `/api/*` route without a valid token, whatever the `Accept` header (there is no redirect). Note: this
framework message is currently in English in both languages.

### 3.3 403 Forbidden

Default denial:

```json
{"message": "ليست لديك صلاحية للقيام بهذا الإجراء."}
```

(English: `"You are not allowed to do this."`.) Specific codes:

```json
{"message": "هذا الحساب معطّل.", "code": "account_disabled"}
```

```json
{"message": "هذا الحساب معطّل.", "code": "account_disabled"}
```

```json
{"message": "This link no longer works. Sign in again and open the file from the app.", "code": "signed_link_unusable"}
```

| `code` | When | Client action |
|---|---|---|
| `account_disabled` | The account was deactivated | Sign out |
| `signed_link_unusable` | An export file or handover print link after the requester's password changed or the account was disabled | Ask the app for a new link |

Authorization is checked **before** validation: a caller who may not act gets 403 (or 404) even for an invalid body.

### 3.4 404 Not found or not visible

```json
{"message": "العنصر المطلوب غير موجود."}
```

(English: `"The requested item was not found."`.) The same body for an id that does not exist and for a record the
viewer may not know exists; the model name and id are never revealed. Always 404 for complaints, evaluations, year
summaries, request history, complaint access logs, HR imports, rooms, candidates, confidential correspondence and user
accounts the viewer may not view. Other modules (leave, memos, circulars, issues, renewals …) may answer 403 for
records you can't act on. A signed file link that no longer works on documents, attachments, photos, contract files,
complaint attachments and letter PDFs answers 404: ask for a new link.

### 3.5 409 Conflict

```json
{"message": "This import preview has expired. Upload the file again.", "code": "import_expired"}
```

| Where | `code` / meaning |
|---|---|
| `POST hr-imports/{id}/confirm`, `PATCH …/choices` (and the store import equivalents) | `import_expired` (upload again), `import_not_ready`, `import_already_applied` |
| `GET exports/{id}/download-link` | The export is not `done` (or has expired): `"The export is not ready (or it has expired)."` |
| Training approve / reject / withdraw | The record is already decided or withdrawn |
| `POST candidates/{id}/convert` | The candidate is already converted |

### 3.6 410 Gone

```json
{"message": "انتهت صلاحية ملف التصدير. اطلب ملفاً جديداً."}
```

Opening an export file (`exports/{id}/file`) after its 24 hours.

### 3.7 413 / 415

The API itself does not answer 413 or 415: a file of the wrong type or size is a **422 on the file field**. A request
body larger than the web server's limit (12 MB in the reference configuration) may be refused by the web server with
413 before it reaches the API; treat it like a size error.

### 3.8 422 Validation and business rules

Field errors:

```json
{
  "message": "The leave type id field is required. (and 1 more error)",
  "errors": {
    "leave_type_id": ["The leave type id field is required."],
    "starts_on": ["The starts on field must be a valid date."]
  }
}
```

Business rules use the same shape with a **pseudo-field** that is not a body field:

```json
{"message": "الرصيد غير كافٍ لهذه الإجازة.", "errors": {"balance": ["الرصيد غير كافٍ لهذه الإجازة."]}}
```

Common pseudo-fields: `balance`, `request`, `evaluation`, `case`, `roles`, `scope`, `status`, `filters`, `format`,
`accused`, `rows.<n>`. Show errors whose key matches a form field next to that field and everything else as a general
alert. Other 422 bodies:

```json
{"message": "…", "code": "no_working_day"}
```

(a misconfigured calendar: every day is a weekend or holiday), and a failed sign-in, always the same:

```json
{"message": "The login details are incorrect.", "errors": {"login": ["The login details are incorrect."]}}
```

### 3.9 429 Too many requests

```json
{"message": "Too many exports. Try again in a few minutes."}
```

Sign-in throttling answers the validation shape: `{"message": "…", "errors": {"login": ["Too many failed login
attempts. Try again in 42 seconds."]}}`. The generic throttle message (`"Too Many Attempts."`) is not translated.

| Limit | Where |
|---|---|
| 5 failed per account and 30 failed per IP, per minute | `auth/login` |
| 30 per minute | `auth/refresh`, `auth/logout` |
| 6 per minute | `auth/forgot-password`, `auth/reset-password`, `auth/confirm-email` |
| 60 per minute | `employees/options`, `store/recipients` |
| 10 filings per hour; 30 messages or attachments per hour | complaints |
| 5 per minute | room count signing (`inventory-counts/{id}/submit` with a password) |
| 5 exports per user per 10 minutes, all formats | `POST exports` |

---

## 4. Roles, permissions and visibility

### 4.1 Detecting the user

From `GET auth/me`:
- `roles[]`: `employee`, `hr`, `ceo`, `deputy_ceo`, `system_admin`, `storekeeper`. Roles stack (e.g. `employee` +
  `hr`); every account with an employee record has `employee`. At most one active `ceo` and one active `deputy_ceo`,
  never the same person, never together with `hr` (decision V20).
- **Department head is not a role:** `managed_department_ids` is non-empty (every managed department **and its
  subtree**). Many "my team" screens depend on it.
- `permissions[]`: the effective permissions. **Prefer permissions over role names**; the system admin can change
  role permissions, so the defaults below can differ per installation.
- `employee` is `null` for accounts without an employee record (e.g. a system admin): hide the "my …" screens.
- Some rights belong to a **role, not a permission**: the complaint channels (`ceo`, `deputy_ceo`), the complaint
  access-log oversight and monthly counts (`deputy_ceo`), complaint settings (`hr`), granting `ceo` / `deputy_ceo` /
  `hr` / `system_admin` (`ceo`, decision V6), sensitive account actions (`ceo` / `deputy_ceo`, decision V7).

Re-fetch `auth/me` after role changes and on app start; managed departments can change at any time.

### 4.2 Default permissions per role

| Role | Default permissions |
|---|---|
| employee | none (self-service only) |
| hr (Administration & HR) | employees.view_all, employees.manage, employees.view_financial, accounts.manage, organization.manage, contracts.view_all, contracts.manage, documents.view_all, documents.manage, document_types.manage, schedules.view_all, schedules.manage, settings.manage, audit.view, leave_types.manage, leave.view_all, leave_balances.manage, leave.record_any_date, approval_chains.manage, delegations.manage, requests.view_all, fault_reports.manage, attendance.view_all, attendance.manage, attendance.devices, store.manage_catalog, store.adjust_stock, store.view_all, store.import, custody.view_all, custody.write_off, custody.import_disputes.decide, inventory.manage, inventory.conduct, roles.grant_storekeeper, evaluations.view_all, evaluations.respond, performance.manage, department_reports.view_all, letters.templates.manage, thank_you.draft, warnings.manage, contracts.renewals.manage, circulars.publish_org, circulars.view_all, memos.view_all, issues.manage, clearance.manage, correspondence.manage, recruitment.manage, training.manage, hr_imports.manage |
| ceo | employees.view_all, attendance.view_all, thank_you.draft, thank_you.approve (+ the `ceo` complaint channel, complaint delegations, granting protected roles, V7 account actions) |
| deputy_ceo | employees.view_all, attendance.view_all, warnings.decide, contracts.renewals.decide, performance.monitor (+ the `deputy_ceo` complaint channel, access-log oversight, monthly complaint counts, V7 account actions, approving thank-you letters to the CEO) |
| system_admin | roles.manage (ordinary permissions only, V8), settings.manage, audit.view (values hidden, V11). Device registration is HR's. |
| storekeeper | store.manage_catalog, store.receive_stock, store.handover, store.view_all, store.import, custody.view_all, custody.manage |

`GET permissions` marks with `sensitive: true` the permissions only the CEO may grant or remove (V8, V33), e.g.
`training.manage`, `recruitment.manage`, `documents.view_all`, `hr_imports.manage`.

### 4.3 Menu per role (default permissions)

✔ = show the section. Department head = `managed_department_ids` non-empty (any role).

| Menu section | employee | dept. head | hr | ceo | deputy_ceo | system_admin | storekeeper |
|---|---|---|---|---|---|---|---|
| Dashboard | ✔ | ✔ | ✔ | ✔ | ✔ | – | ✔ |
| My profile, documents, contracts, custody, request history | ✔ | ✔ | ✔ | ✔ | ✔ | –¹ | ✔ |
| My requests (leave, needs, corrections, items, memos, fault reports) | ✔ | ✔ | ✔ | ✔ | ✔ | –¹ | ✔ |
| My attendance | ✔ | ✔ | ✔ | ✔ | ✔ | –¹ | ✔ |
| Approvals inbox + my decisions | ✔² | ✔ | ✔ | ✔² | ✔² | – | ✔² |
| Delegations | – | ✔ | ✔ (all) | – | – | – | – |
| Team (employees, attendance, leave calendar, balances) | – | ✔ (subtree) | ✔ (all) | employees + attendance | employees + attendance | – | – |
| Employees admin (create / edit / terminate, contracts, documents) | – | – | ✔ | view | view | – | – |
| Termination requests (protected accounts, V19) | – | – | ✔ (submit) | ✔ (decide) | ✔ (decide) | – | – |
| Clearances | – | – | ✔ | –³ | –³ | – | – |
| Organization (departments, job titles) | view | view | ✔ | view | view | view | view |
| Schedules, holidays, leave types, approval chains | – | – | ✔ | – | – | – | – |
| Attendance admin (imports, unmatched, punches, devices, quarantine) | – | – | ✔ | – | – | – | – |
| Store and custody | catalog + my requests | + team requests, follow-up, counts | ✔ (catalog, stock, write-offs, counts, close, imports) | – | – | – | ✔ (catalog, receipts, handovers, custody, imports) |
| Rooms | – | own department's rooms | ✔ | – | – | – | ✔ |
| Complaints | ✔ (file, mine) | + handling | + handling (HR channel) | + very confidential, delegations | + monthly counts, access-log oversight | – | ✔ |
| Evaluations | mine | + to evaluate, department reports | all, criteria, reopen / reassign, HR responses | – | monitor (consistency, cycles) | – | mine |
| Letters: thank-you | mine | team (title + date) | all, draft | draft + approve | approve (letters to the CEO) | – | mine |
| Letters: warnings and templates | mine | recommend (team) | manage, templates | decide (cases about the Deputy) | decide | – | mine |
| Contract renewals | – | – | ✔ (recommend, inform) | decide (cases about the Deputy) | decide | – | – |
| Circulars | received | + publish to my department | publish org-wide, all | received | received | – | received |
| Memos and issues | ✔ | + team | all, manage issues | ✔ | ✔ | – | ✔ |
| Fault reports | ✔ (report, mine) | + my departments | manage all | ✔ | ✔ | – | ✔ |
| Correspondence | assigned letters | assigned letters | ✔ | read all | read all | – | assigned letters |
| Recruitment | – | own department's candidates | ✔ | – | – | – | – |
| Training | mine (submit) | own department (read) | ✔ (verify) | read all | read all | – | mine |
| HR go-live imports | – | – | ✔ | – | – | – | – |
| Exports and reports | per list | per list | ✔ | per list | per list | – | per list |
| Settings | – | – | ✔ | – | – | ✔ | – |
| Audit log | – | – | ✔ (all values) | – | – | ✔ (values hidden) | – |
| Users and roles | – | – | accounts of employees, grant storekeeper | grant protected roles; accounts of hr / sysadmin / the Deputy; read-only list | accounts of hr / sysadmin / the CEO; read-only list | ordinary permissions | – |

¹ Only when the account has an employee record. ² Approval steps can target any role configured in
`approval-chains`: show the inbox to everyone and let it be empty. ³ Only when no other active HR member can act
(decision CLR-C1).

### 4.4 404 versus 403

- **404** = does not exist **or you may not know it exists** (see 3.4). Show "not found".
- **403** = you can see it (or the screen) but may not do this action, or you lack the permission for a whole area.
- Lists are scoped on the server: never filter for security on the client, only for convenience. A filter outside
  your scope returns an empty list.

---

## 5. Files

### 5.1 Downloads (signed links)

Files are never served with the Bearer token. Ask for a link, then open it:

| File | Ask for the link | Notes |
|---|---|---|
| Request attachment (leave, needs, …) | `GET attachments/{id}/download` | Restricted (medical) files appear to managers as `{id, restricted: true}` only |
| Employee document | `GET documents/{id}/download` | |
| Contract file | `GET contracts/{id}/file` | `404` when the contract has no file |
| Employee photo | `GET employees/{id}/photo` | Usable in `<img src>`; `404` = no photo |
| Complaint attachment | `GET complaints/{id}/attachments/{attachmentId}/download` | Access re-checked and logged at download |
| Thank-you letter PDF | `GET thank-you-letters/{id}/pdf-link` | Drafts are watermarked |
| Warning PDF | `GET warnings/{id}/pdf-link` | |
| Export file | `GET exports/{id}/download-link` | 409 while not `done` |
| Handover print | `GET handovers/{id}/print-link` | An Arabic HTML page: open in a new tab |
| Room count form | `GET inventory-counts/{id}/pdf-link`, `…/docx-link` | |
| Correspondence attachment | `GET correspondence/{id}/attachments/{a}/link` | |
| Candidate CV | `GET candidates/{id}/cv-link` | Served as `cv.pdf` |
| Training certificate | `GET trainings/{id}/certificate-link` | |

Answer: `{"data": {"url", "expires_at"}}`. The URL is valid **5 minutes**, bound to you, and needs no token. Fetch it
right before opening; never cache it and never build file URLs yourself. Links stop working when your password
changes or your account is disabled (404, or 403 `signed_link_unusable` for export files and
handover prints): ask for a new one.

### 5.2 Uploads

`multipart/form-data`. Multiple files: `attachments[]`.

| What | Types | Maximum |
|---|---|---|
| Documents, contract files, request / leave / circular / memo / complaint / correspondence attachments, handover scans, letter evidence and signed copies, training certificates | `pdf`, `jpg`, `jpeg`, `png` (checked by content) | 10 MB (memos up to 5 files; correspondence 10 per letter) |
| Photos (`employees/{id}/photo`, `me/photo`) | `jpg`, `jpeg`, `png`, must be a real image | 2 MB |
| Candidate CV | `pdf` | 10 MB |
| Attendance import | ZKTeco attlog or CSV `fingerprint_id,punched_at` | 5 MB |
| Store and HR imports | `.xlsx` (checked by content) | setting `store_import_max_mb` (10 MB), `store_import_max_rows` (10,000) |

Endpoints that take files: leave requests (+ `leave-requests/{id}/attachments`), administrative needs, fault reports
(photo), employee photo, employee documents, contracts (`file`; to replace it on update send `POST contracts/{id}` with
`_method=PATCH`), complaint attachments, handover scans, circulars, memos, warnings (evidence, response file, signed
copy), thank-you signed copy, attendance import, correspondence, candidates' CVs, trainings, store and HR imports.

---

## 6. Screens by module

**Who** = who may call it (anyone else gets 403 or 404). Buttons follow `abilities`; the notes say when they apply.

### 6.1 Dashboard

`GET dashboard`: the widgets of each account type you hold (several types: all of them, each key once). A `count`
widget equals the `meta.total` of the list in its `link`, opened as you; a `grouped` widget holds entries, each with
its own `value` and `link`; a `value` widget has no link. Computed on request and cached up to 60 seconds per user,
rebuilt at once when your roles, permissions or departments change. The system admin gets no widgets. No restricted
leave type, leave reason or salary appears in any widget (DASH-D6).

**My home (V45).** `GET me/home`: the signed-in employee's dashboard in one call. Each part is the `data` of its own endpoint for the same user (absent when refused): profile, leave_balances, attendance_month, schedule, evaluations, evaluation_summary, warnings, thank_you_letters, circulars, circulars_pending, memos, leave_requests, trainings, custody, contracts, unread_notifications; `meta.totals` = each list's full count. 404 without an employee record.


### 6.2 Profile and employee file

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| My profile | users with an employee record | `GET me/profile` (404 without one), `PATCH me/profile`, `POST me/photo`, `GET employees/{id}/photo` | |
| Employee file (tabs) | the employee, their managers (subtree), `employees.view_all` | `GET employees/{id}`, `GET employees/{id}/overview`, `GET employees/{id}/job-history`, `GET employees/{id}/documents`, `GET employees/{id}/contracts`, `GET employees/{id}/custody`, `GET employees/{id}/leave-balances`, `GET employees/{id}/schedule?date=`, `GET employees/{id}/attendance…`, `GET employees/{id}/evaluations/summary?year=`, `GET employees/{id}/clearance` | Financial fields only for `employees.view_financial` and oneself. Contracts tab: the employee and `contracts.view_all` only (managers get 403: hide the tab). Documents tab: managers see only types `visible_to_manager` (never financial ones; warnings and contract letters are hidden from managers). |
| Request history (tab) | the employee, their managers, `requests.view_all` (all types); holders of one per-type right (`leave.view_all`, `store.view_all`, `attendance.view_all`, `memos.view_all`, `fault_reports.manage`) see only those types; others 404 | `GET employees/{id}/request-history` (cursor) | One timeline of leave, hourly leave, administrative needs, item requests, fingerprint corrections, memos and fault reports (never complaints): status, pending step, submitter, final decision, outcome; no reasons or attachments. A row opens the request's own screen. |
| Decisions log | own; another user via `?user_id=` / `?employee_id=` for `requests.view_all` or a manager above that person | `GET approvals/decisions?request_type=&decision=approved\|rejected&from=&to=` | Approvals and rejections the user made (also as a delegate: `on_behalf_of`), newest first. Open the request with `request.request_type` + `request.subject_id`. |
| Pickers | | `GET employees/options?search=` | A light employee lookup for forms (60 per minute). |

### 6.3 Organization

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Department tree | everyone | `GET departments/tree`, `GET departments/{id}` | |
| Departments admin | `organization.manage` | `GET departments`, `POST departments`, `PATCH departments/{id}` (`manager_employee_id: null` removes the manager), `POST departments/{id}/activate`, `POST departments/{id}/deactivate` | Deactivate fails (422) while the department has active employees or sub-departments (the error lists them). Activate fails while the parent is inactive. |
| Job titles | read: everyone; write: `organization.manage` | `GET/POST job-titles`, `PATCH job-titles/{id}`, `DELETE job-titles/{id}` | Delete only while unused (else 422: offer `is_active: false`). |

### 6.4 Employees, documents, contracts

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Employee list | `employees.view_all` (all) or a manager (subtree); others 403 | `GET employees` | |
| Create employee | `employees.manage` | `POST employees` (optional `contract` block) | Also creates the login account: show `account.temporary_password` **once** to HR. |
| Edit employee | `employees.manage` | `PATCH employees/{id}`, `POST employees/{id}/photo` | Changing the department or job title opens a new job-history period from `effective_date`. `room_id` sets the employee's room. |
| Terminate | `employees.manage` | `GET employees/{id}/termination-checks` (open custody warning), then `POST employees/{id}/terminate` | Blocked (422) while the employee heads a department. Disables the login and opens a clearance. Protected accounts: 202 and a termination request (6.17). |
| Documents | view: see 6.2; upload / delete / restore: `documents.manage` | `POST employees/{id}/documents`, `DELETE documents/{id}`, `POST documents/{id}/restore`, `GET documents/{id}/download` | `expires_on` only for types with an expiry. Upload pickers hide types with `is_system: true` (created by the app only). |
| Document types | read: everyone; write: `document_types.manage` | `GET/POST document-types`, `PATCH document-types/{id}` | Never deleted: `is_active: false`. |
| Contracts | view: the employee and `contracts.view_all`; write: `contracts.manage` | `GET/POST employees/{id}/contracts`, `PATCH contracts/{id}`, `DELETE contracts/{id}` (soft), `GET contracts/{id}/file`; HR's all-contracts screen `GET contracts` (filters `status`, `ends_before`, `employment_type`; HR may sort and filter by salary) | `ends_on` required for `fixed_term` and `trainee`; no overlaps. Employment types: permanent, fixed_term, part_time, trainee. `current_salary` / `salary` are **absent** for everyone but the employee and HR; the decider of an open renewal or termination case also sees that one salary while it awaits their decision. |

### 6.5 Work calendar, schedules, holidays

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Company calendar | everyone | `GET calendar/working-days?from=&to=` | Per date: weekend / holiday / working day. |
| Holidays | read: everyone; write: `schedules.manage` | `GET holidays?year=`, `POST holidays`, `PUT/PATCH holidays/{id}`, `DELETE holidays/{id}` | Yearly-repeating holidays ≤ 31 days. |
| Work schedules | `schedules.view_all`; write `schedules.manage` | `GET/POST schedules`, `GET schedules/{id}`, `PUT/PATCH schedules/{id}`, `DELETE schedules/{id}` | Hours are **versioned**: `current_version` + `versions[]`; sending `days` requires `effective_from`. Night shifts: `crosses_midnight`. Delete blocked while in use. |
| Assignments | same | `GET/POST schedule-assignments`, `PUT/PATCH/DELETE schedule-assignments/{id}` | Scope company / department / employee; precedence employee > department (nearest) > company. |
| Overrides (e.g. Ramadan) | same | `GET/POST schedule-overrides`, `PUT/PATCH/DELETE schedule-overrides/{id}`, `POST …/{id}/approve`, `POST …/{id}/reject` `{note}`, `POST …/{id}/withdraw` | Everyone or targeted departments / employees; the most specific wins. See the two-person rule below. |
| Employee schedule | the employee, managers, `schedules.view_all` | `GET employees/{id}/schedule?date=` | `hours` is `null` on weekends and holidays. |

**Two-person rule for overrides.** A new override covering a past date (or today after a target's workday started),
an edit of an applied override (`202`, `changes_pending: true`, the proposal in `pending_changes`; the top-level fields
stay what applies) and a deletion (`202`, `deletion_pending: true`) wait for another HR member, the CEO or the Deputy
CEO. Show the pending state and who must approve; the CEO / Deputy see only what waits for them. An approver may
reject with a note; the requester may withdraw. Only the pending part is discarded.

### 6.6 Approvals inbox and delegations

All approval-based requests (leave, administrative needs, fingerprint corrections, item requests, memos) are decided
through the **same two endpoints**. Routing (decision V29): employee → department manager → HR. A manager's own
request, or a department without a manager, goes straight to HR. An active HR member's own request is approved at
once (V44: earlier steps `skipped` with `skip_reason: "hr_auto_approved"`, the last step `approved` by the HR member).
The CEO and the Deputy CEO are never in these chains. Nobody approves their own request or two steps of one request. A pending step is reminded after 2 working
days and escalated after 3 (LV-R17); a manager on leave keeps their approvals (V12).

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Inbox | everyone (usually managers and HR) | `GET approvals/inbox`, `GET approvals/pending?overdue=1` | Oldest first. Each row: `step`, `acting_as` (`assignee` \| `delegate` \| `role`), `request` {id, request_type, subject_id, status, requester (with department), submitted_by, submitted_at}. Never your own requests. |
| Approve / reject | the step's approver | `POST approval-steps/{stepId}/approve` `{note?}`, `POST approval-steps/{stepId}/reject` `{reason}` (required) | Returns the approval with its steps. Show "on behalf of …" when `acting_as = delegate`. Item requests: the final approver may lower quantities first (`PATCH item-requests/{id}/lines`). |
| Request detail (any type) | see each module | the module's `GET …/{id}` | Every detail has the approval steps and a timeline. Step statuses: `waiting`, `pending` (current), `approved`, `rejected`, `skipped`. Instance statuses: `pending`, `approved`, `rejected`, `cancelled`, `completed`. |
| Delegations | managers (own); `delegations.manage` (any manager) | `GET delegations?include_revoked=1`, `POST delegations`, `POST delegations/{id}/revoke` | A manager lets one active employee approve their steps between two dates (from today). One per manager at a time. |
| Approval chains | `approval_chains.manage` | `GET approval-chains`, `GET/PATCH approval-chains/{id}`, `PUT approval-chains/{id}/steps` | Steps: `department_manager` or `role` (never CEO / Deputy). Changes apply to new requests only. An inactive chain blocks submissions of its type (422). |

### Approvals inbox rows (`GET approvals/inbox`)

Each row describes the request without fetching it. Fields (all existing fields are kept as well):

```json
{
  "step_id": "uuid",
  "request_type": "leave | store_item | administrative_need | fingerprint_correction | memo",
  "subject_id": "uuid",
  "reference": "IR-2026-0005",
  "title": "طلب مواد: 3 مواد",
  "requester": {"employee_id": "uuid", "name": "…", "department": {"id": "uuid", "name": "…"}},
  "submitted_at": "2026-11-25T09:15:00+03:00",
  "step": {"position": 1, "kind": "department_manager", "label": "موافقة مدير القسم"},
  "status": "pending"
}
```

- `reference`: item requests (`IR-…`) and memos (`MM-…`); `null` for leave, administrative needs and fingerprint
  corrections (they have no document number). Open the detail page from `request_type` + `subject_id`.
- `title` and `step.label` follow `Accept-Language`. The title shows only what this approver may already see on the
  request (a restricted leave type shows as "Leave"; never salary or confidential content).
- Filter: `?request_type=<type>` (alias `type`, one or more values); without it, every type. An unknown or conflicting
  value → `422`.
- `meta.counts_by_type` = `{leave, store_item, administrative_need, fingerprint_correction, memo}` over the approver's
  whole inbox (every page, ignoring the type filter), so per-type badges stay right while a filter is applied; it
  equals each type's filtered `meta.total` and the dashboard approvals counter (which may lag by up to 60 seconds).
- `GET approvals/pending` is a different, oversight list (a head sees every pending step in their departments, HR sees
  all); use the inbox for "waiting for me".

### 6.7 Requests feed

`GET requests/feed?scope=mine|team|awaiting_me`. Rows: `{type, id, employee: {id, name}, status, submitted_at,
leave_type, abilities: {decide, withdraw, cancel}}`; `type` is `leave_request`, `administrative_need`,
`fingerprint_correction`, `item_request`, `memo` or `fault_report`: open the row with the type's own endpoint.
`decide: true` means a step waits for you (decide it in the inbox). `team` = the departments you head (never your own
requests) plus every type whose view-all permission you hold. A restricted leave type reads
`{id: null, code: null, name: "Leave", unit}`. Cursor paging; no totals.

"On behalf" submissions (leave, needs, corrections, item requests, memos) skip the manager step: show the
`employee_id` picker only to managers, listing their subtree's employees.

### 6.8 Leave

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| New leave request | oneself; a manager for staff (`employee_id`); HR records for anyone | `GET employees/{id}/leave-types/available?date=`, `POST leave-requests/quote` (dry run, call on every form change), `POST leave-requests` (multipart) | Body: `leave_type_id, starts_on, ends_on?, day_part (full\|hours), starts_at?, ends_at?` (hourly: same day, `H:i`, 15-minute steps), `reason`, `attachments[]`. The quote returns days, `balances[]` (before / after / sufficient) and `attachment_required`, and the exact 422 the submission would give. Disable submit when `sufficient = false`. HR (`leave.record_any_date`) for another employee: recorded and **approved at once**. |
| My / team leave | own, on-behalf, subtree; `leave.view_all` all | `GET leave-requests` (filters employee, department, status, type, from / to) | Statuses: pending, approved, rejected, cancelled, completed. Managers don't see restricted-type reasons. |
| Leave detail | employee, submitter, managers, `leave.view_all`, step approvers | `GET leave-requests/{id}` | **Withdraw** (pending; employee / submitter) `POST …/withdraw`; **Cancel** (approved, before the first day; employee or HR) `POST …/cancel`; **Shorten** (approved; HR) `POST …/shorten` `{ends_on}`; **Add attachment** (pending: employee / submitter; HR also when approved, e.g. a medical report) `POST …/attachments`. |
| Leave calendar | managers (subtree, without themselves), `leave.view_all` | `GET leave-calendar?from=&to=` (≤ 93 days) | Restricted types (sick, maternity) appear to managers with the masked leave type. |
| Balances | the employee, managers, `leave.view_all` | `GET employees/{id}/leave-balances?date=`, `GET employees/{id}/leave-balances/history?…`, team: `GET leave-balances` | Pending requests are `reserved` (already deducted from `available`). |
| Balance admin | `leave_balances.manage` | `POST employees/{id}/leave-balances/opening`, `POST employees/{id}/leave-balances/adjustments` (reason), `GET/POST employees/{id}/leave-entitlements`, `DELETE leave-entitlements/{id}` | Opening balances for many employees at once: section 8. |
| Year-end choice (V53) | the employee (choose, December only); whoever sees the balances (read) | `GET employees/{id}/leave-year-end`, `PUT employees/{id}/leave-year-end/{leave_type_id}` `{choice: carry_over \| payout}` | All of the remaining days either way; changeable until 31 December. No choice → payout. Show the buttons when `can_choose`. |
| Year-end payouts (V53) | `leave_balances.manage`, never one's own | `GET leave-payouts?status=&year=`, `POST leave-payouts/{id}/approve` `{note?}`, `POST leave-payouts/{id}/reject` `{note}` | Pending first. Approve: the days stay paid out (money outside the system). Reject: carried over to the next year. |
| Leave types | read: everyone; write: `leave_types.manage` | `GET/POST leave-types`, `PATCH leave-types/{id}`, `GET/PUT leave-types/{id}/entitlements` | Never deleted (`is_active: false`). |

### 6.9 Administrative needs and fault reports

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Administrative needs | own / on behalf; list: own, submitted, subtree; `requests.view_all` all | `GET/POST administrative-needs` (filters `search`, `from`, `to`), `GET administrative-needs/{id}`, `POST …/{id}/withdraw` | Chain: manager → HR (approve = completed with an optional note; reject needs a reason). Statuses: pending, rejected, cancelled, completed. |
| Fault reports | report: any employee; list: own and departments I head; `fault_reports.manage` all | `GET/POST fault-reports` (optional photo, optional `custody_record_id`), `GET fault-reports/{id}`, `POST fault-reports/{id}/status` `{status, note?}` | No approval chain: straight to HR. Statuses: open → in_progress → resolved \| closed_not_fault (note required); final states can't change. |

### 6.10 Attendance

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| My attendance | the employee (and managers / `attendance.view_all` for others) | `GET employees/{id}/attendance?from=&to=` (≤ 93 days), `GET employees/{id}/attendance/monthly?year=&month=`, `GET employees/{id}/attendance/punches?from=&to=` | Day statuses: present, absent, incomplete, on_leave, holiday, weekend, not_scheduled. Days not computed yet are absent from the list (days are finalised hourly once their punch window has closed). |
| Team days | managers (subtree), `attendance.view_all` | `GET attendance/department?department_id=&from=&to=` (≤ 93 days, optional `employee_id`) | Rows per employee per day, paged by employee. |
| Team month | same | `GET attendance/monthly?department_id=&year=&month=` | Per employee and a department total. |
| Fingerprint corrections | own / on behalf; list: own, submitted, subtree; `attendance.view_all` all | `GET/POST attendance/corrections`, `GET attendance/corrections/{id}`, `POST …/{id}/withdraw` | Approval-based. One per day, from the day up to N working days after it (setting `attendance_correction_window_working_days`). Reason required. Statuses: pending, approved, rejected, cancelled. |
| Manual punches (HR) | `attendance.manage` | `POST attendance/punches`, `PATCH attendance/punches/{id}` (changing the time voids and creates a punch, 201), `POST attendance/punches/{id}/void` | Voided punches stay visible (`is_voided`, who / when / why). Sources: device, import, manual, correction. |
| Imports (HR) | `attendance.manage` | `POST attendance/imports` (multipart), `GET attendance/imports`, `GET attendance/imports/{id}` | The upload answer is the only place with invalid-line details. |
| Fingerprint ids (HR) | `attendance.manage` | `GET attendance/fingerprints?unmapped=0\|1` (not paginated), `PUT attendance/fingerprints/{id}` body `{employee_id: uuid\|null}`, `GET attendance/logs?employee_id=&from=&to=` | The ONE way to link: link, re-link (clears the id from the previous holder; replaces the employee's other id) or unlink (`null`). All device / import punches of the id (voided too) move to the employee and the affected `attendance_days` are recalculated. Numeric ids ignore leading zeros (`0007` = `7`). The upload answer (`POST attendance/imports`) lists the file's still unlinked ids in `unmapped`. |
| Quarantine (HR) | `attendance.manage` | `GET attendance/quarantined-punches`, `POST attendance/quarantined-punches/{punch}/release`, `POST …/release-batch`, `POST …/{punch}/void` | Punches from an unapproved device or IP wait here, with `employee` and `device`. |
| Devices | `attendance.devices` (HR) | `GET/POST attendance/devices`, `GET/PATCH attendance/devices/{id}`, `POST attendance/devices/{id}/approve` | Never deleted: `is_active: false`. The serial can't change. A new device or an IP change is `approval_status: pending` until **another** person approves it (not its registrant or last IP changer); its punches stay quarantined meanwhile. The CEO / Deputy see the devices waiting for them. |

**Disputed absence.** An employee who thinks an absence or a missing punch is wrong has two existing ways:

| Case | What the employee does | Endpoint |
|---|---|---|
| The day is wrong (absent, or one punch missing) and they were at work | A **fingerprint correction** for that date with the times (`requested_in` and / or `requested_out`) and a required reason; once approved, the day is recalculated | `POST attendance/corrections` `{date, requested_in?, requested_out?, requested_out_next_day?, reason}` |
| Anything else (the device was down, a wrong rule) | A **memo of type `problem`**; it becomes a tracked issue for HR | `POST memos` `{type: "problem", subject, body}` |

Offer both from the "recorded absent" / "missing punch" notification and from the attendance day view.

### 6.11 Store, item requests, handovers, custody, inventory

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Catalog | everyone (quantities only for `store.view_all`) | `GET store/categories`, `GET store/items`, `GET store/items/{id}`; write: `POST store/categories`, `PATCH store/categories/{id}`, `POST store/items`, `PATCH store/items/{id}` (`store.manage_catalog`); `GET store/items/{id}/units`, `GET store/items/{id}/movements` (`store.view_all`) | Employees see `availability` (available / out_of_stock). Kinds: consumable, returnable. Never deleted. |
| Stock | `store.receive_stock` / `store.adjust_stock` / `custody.write_off` | `POST store/receipts`, `POST store/adjustments` (reason), `POST store/write-offs` (reason) | Never below zero (422). |
| Item requests | oneself, a manager on behalf, or shared custody (`for_department_id`: the department's manager) | `GET/POST item-requests`, `GET item-requests/{id}`, `POST …/{id}/withdraw` | Numbered `IR-YYYY-NNNN`. Approval: manager → HR; the final approver may **lower quantities** with `PATCH …/{id}/lines` before approving. Statuses: pending, approved, rejected, cancelled, partially_handed_over, handed_over, closed. |
| Storekeeper queue | `store.handover` | `GET item-requests?ready=1`, `POST item-requests/{id}/handovers` (partial allowed) | **Close the rest** `POST item-requests/{id}/close` (`store.adjust_stock`). |
| Handovers | list: by scope; direct: `store.handover` | `GET/POST handovers`, `GET handovers/{id}`, `GET handovers/{id}/print-link`, `POST handovers/{id}/acknowledge` (the receiving employee, once), `POST handovers/{id}/attachments` (signed scan) | Numbered `HO-YYYY-NNNN`. Until acknowledged the custody is not the employee's responsibility: show **Acknowledge** to the receiver. |
| Custody | the holder, their managers, `custody.view_all` | `GET employees/{id}/custody?status=all`, `GET departments/{id}/custody` | **Return** `POST custody/{id}/return` (`custody.manage`; good → stock, damaged → HR decides; optional proof `file`, V60), **Transfer** `POST custody/{id}/transfer` (`custody.manage`; `room_id` to move between rooms), **Write off** `POST custody/{id}/write-off` (`custody.write_off`, reason), **Split by condition** `POST custody/{id}/split {condition, quantity}` (HR, storekeeper), **Decide damaged return** `POST custody-returns/{id}/decision` (`custody.write_off`: repaired / written_off). Statuses: open, returned, written_off, transferred. |
| All custody | `custody.view_all` (HR, storekeeper) | `GET custody?status=&holder_type=&employee_id=&department_id=&item_id=` | Default status = all. Rows include the holder and `open_quantity`. |
| Custody record | personal: the holder, their managers; shared: the department's managers; `custody.view_all` | `GET custody/{id}` | The handover (number, acknowledged, `handed_over_by {id, name}`, `handed_over_at`), returns, write-offs and count history. |
| Damaged returns queue | `custody.write_off` or `custody.view_all` | `GET custody-returns?status=pending_decision\|decided&condition=&employee_id=` | `pending_decision` = damaged, not yet decided, **oldest first**. Each row embeds the custody record. |
| Inventory schedules | `inventory.manage` (HR) | `GET/POST inventory-schedules`, `PATCH inventory-schedules/{id}` | The daily job opens the counts (one per room; one per department's room-less shared custody). |
| Inventory counts (V38) | see / fill / submit: `inventory.conduct` (HR and the storekeeper) on **any** room or department; **HR and the storekeeper only** (V44); see only: `inventory.manage`, `custody.view_all`, the department's managers and the room's viewers | `GET inventory-counts`, `GET inventory-counts/{id}`, `PUT inventory-counts/{id}/lines`, `POST …/{id}/submit`; **fill from a file (V49)**: `POST …/{id}/import` (multipart `file`: .xlsx / .docx / text PDF, ≤ 10 MB; the table needs an item and a quantity column; the count stays open; `meta.import` lists unmatched rows, warnings and items missing from the file), `GET …/{id}/files/{file_id}` downloads the original; open now: `POST inventory-counts {room_id \| department_id}` (`inventory.conduct`) | Statuses: open → completed. **Submit is final**: nothing is reviewed or applied to custody or stock. The result shows the differences (`discrepancy_count`; per line `difference`, `has_discrepancy`, condition); when a completed count differs, HR (`inventory.manage`) gets a notice (never the counter). **Open now**: exactly one of `room_id` (an active room, counted even when empty; lines pre-filled from the room) or `department_id` (its room-less shared custody); due today, no schedule, no "count due" notice. `201`; `403` without `inventory.conduct` (before validation); `409 {code: "count_already_open"}` when that room / department already has an open count; `422` for an inactive or unknown room, both or neither target, or a department with no shared custody outside rooms. ⚠ `POST inventory-counts/{id}/review` is removed: always `410`. |
| Existing custody of an employee (V54) | HR (`inventory.manage`), from the employee's record | `POST employees/{id}/custody/registrations` `{given_on?, lines: [{item_id \| item_name, quantity, condition, serial?, notes?}]}` | No request, no stock: a registration handover the employee acknowledges. Never oneself; active employees only; `given_on` not in the future nor before the hire date. |
| Recipient picker | the storekeeper | `GET store/recipients?search=` | Active employees only: id, name, employee number, department (V25). |

### 6.12 Rooms and room inventory

Rooms hold **department custody** (air conditioners, furniture …); personal custody stays per employee (decisions
RM-R1–RM-R11). Rooms are visible to HR, the storekeeper, the head of the room's **exact** department and the room's
responsible person. Everyone else gets 404 or an empty list; **employees see no rooms**.

| Screen | Endpoints | Notes |
|---|---|---|
| Rooms | `GET rooms?department_id=&general=&is_active=&search=`, `GET rooms/{id}`; HR: `POST rooms`, `PATCH rooms/{id}` | A room has no responsible of its own: its department's head is in charge (V45). General rooms (meeting room, kitchen …) belong to HR's department. |
| Room contents | `GET rooms/{id}/custody` → `{room, lines, personal}` | `lines`: the room's custody (item, quantity, `condition` new / used / damaged, `serial`, `notes`). `personal`: read-only, the personal custody of employees whose room this is (not counted). |
| Register without stock (HR) | `POST rooms/{id}/registrations {lines: [{item_id \| item_name, quantity, condition, serial?, notes?}]}` | A registration handover (`HO-…`, no stock movement); an unknown item name is added to the catalog at zero stock. |
| From the store | `POST handovers` (department) with `room_id` | Only a room of that department. |
| Employee's room | `PATCH employees/{id} {room_id}` (HR) | `EmployeeResource.room` only for viewers who may see that room. |

**Room counts** (the paper form "استمارة جرد محتويات الغرفة", blank copy in `docs/templates/`):
- HR schedules per room or department (`inventory-schedules` with `room_id`); a department schedule opens one count
  per room.
- The responsible person fills `PUT inventory-counts/{id}/lines`. Lines open pre-filled; a mixed condition goes in
  `lines.*.conditions: [{condition, quantity}]`, summing to `counted_quantity`.
- The responsible person (or an `inventory.conduct` holder, V38) **signs** with `POST inventory-counts/{id}/submit {password}`
  (wrong password 422; 5 per minute); the signer is recorded. The count is then final (`completed`); differences go
  to HR.
- Print / Word: `GET inventory-counts/{id}/pdf-link` and `…/docx-link`. Arabic, right-to-left, A4: title, room or
  department name, count date, the table (ت · اسم المادة أو الغرض · العدد · الحالة), then the responsible person's name,
  the electronic signature (name and time) and the signing date. Conditions print as جديد / مستعمل / تالف; mixed
  conditions on separate rows; a serial as "(S/N …)".
- Import: `POST store/imports` with `template=rooms` (HR only), one sheet per room laid out like the form; export key
  `room_inventory` (section 7).

### 6.13 Complaints (most sensitive)

Rules for the whole module:
- **A complaint you may not see is always 404**, never 403. Lists and counters include only what you may see.
- **A handler's name is never shown to the complainant**: the API returns a role label only.
- The response shape depends on `viewer_role`: `complainant`, `handler`, `disclosed`.
- Notifications about complaints are content-free (generic push and email texts).
- Levels: `normal` → department head, then HR; `confidential` → HR; `very_confidential` → the CEO alone. Complaints
  against the Deputy CEO are very confidential (the CEO only, never a CEO delegate). The CEO cannot be named as the
  accused, directly or through a department the CEO heads directly (422 on `accused`, decision V30); the CEO is not
  offered in the accused picker. The CEO's own complaint against HR staff goes to the Deputy CEO alone. Older
  complaints filed against the CEO (`ceo_accused`) stay with the Deputy CEO until closed.
- A vacant CEO / Deputy seat or no eligible HR handler: the complaint is accepted and waits (V22).

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| File a complaint | any employee, for themselves (no anonymity, no on-behalf) | `GET complaints/accused-options?search=`, `POST complaints/level-preview`, `POST complaints` | 1–5 accused (employees and / or departments). Call the preview whenever the accused change and show the **minimum level** they force (the complainant's manager → confidential; HR staff → very_confidential). The complaint can't be filed lower; filing raises it automatically. Reference `CMP-XXXX-XXXX`. |
| My complaints / handling | everyone | `GET complaints?scope=mine\|handling\|all`, `GET complaints/dashboard` | Statuses: open, in_progress, closed. |
| Complaint detail | complainant, current handlers, disclosed people | `GET complaints/{id}` (every read is logged) | **Take** `POST …/take` (become the assigned handler → in_progress), **Assign** `POST …/assign`, **Forward to HR** `POST …/forward` (a department manager, normal level only; loses access), **Raise level** `POST …/raise` (complainant while open, or a handler; never lower; earlier handlers lose access), **Close** `POST …/close` (closing note the complainant reads; final), **Disclose** `POST …/disclose` (after closing: chosen accused people or the accused's manager see status and closing note). |
| Messages | complainant: `shared` only; handlers: `shared` or `internal` | `GET/POST complaints/{id}/messages` | Read-only after closing. Mark internal messages clearly. |
| Attachments | same audiences | `GET/POST complaints/{id}/attachments`, `GET complaints/{id}/attachments/{attachmentId}/download` | PDF / JPG / PNG ≤ 10 MB, encrypted at rest. |
| Access log | current handlers | `GET complaints/{id}/access-log` (filters `from`, `to`, `action`) | Who / when / action / ids. |
| Access-log oversight | `deputy_ceo` role | `GET complaint-access-logs?complaint_ref=`, `GET complaint-access-logs/summary` | Group rows by the opaque `complaint_ref`. For complaints the Deputy doesn't handle: no complaint id, level, number or people; `action` is `viewed` / `updated`; complainant, accused, disclosed and assigned handler are masked; anyone else is named with `user_role`. Never link a row to a complaint screen. |
| Complaint delegations | the CEO, personally | `GET/POST complaint-delegations`, `POST complaint-delegations/{id}/revoke` | `channel: ceo` only; the Deputy CEO can't be a delegate. |
| Monthly counts | `deputy_ceo` role | `GET complaints/stats/monthly?year=&month=` | Counts only; 1–2 shown as `"<3"`. |
| Complaint settings | `hr` role | `PATCH settings` (`complaints_escalation_user_id`, `complaints_overdue_working_days`) | Overdue complaints go to that HR director, never to the CEO. |

### 6.14 Evaluations, department reports, cycles

An evaluation is visible **only** to the employee (once submitted), their evaluator and the managers above, and HR.
Anyone else, including the CEO and the Deputy CEO, gets **404**. Nobody acts on their own form.

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Evaluations list | everyone (filtered) | `GET evaluations?scope=mine\|to_evaluate\|all&cycle_id=&department_id=&employee_id=&status=&year=&month=` | Statuses: draft, submitted, acknowledged, excluded. `to_evaluate` = the evaluator's forms (HR fills top-level managers' forms). |
| Add an evaluation (V41) | HR (`performance.manage`) or one of the employee's managers | `POST employees/{id}/evaluations {year, month}` | Opens the employee's draft form for a month (this month or earlier) without waiting for the monthly opening; `201` with the form. Added by a manager: that manager evaluates it; by HR: the usual evaluator, or Administration. `422`: already has a form that month, future month, final year, no criteria, CEO / Deputy CEO, not active or hired after the month. Oneself / no right: `403`; outside your scope: `404`. |
| Evaluation form | viewers above | `GET evaluations/{id}` | Criteria (frozen per cycle) with `grade` 1–5 and `grade_label`; `attendance` (live on drafts, frozen at submission); comment, HR response; `comment_history` = comments from before a reopen (label them as earlier). |
| Evaluator | the evaluator (draft) | `PUT evaluations/{id}/scores` (partial saves allowed), `POST …/submit` (all criteria graded), `POST …/exclude` `{reason}` | Excluded counts as done. |
| Employee | the employee | `POST …/acknowledge` (submitted), `POST …/comment` `{comment, is_objection}` | One comment, within 5 working days of the (re)submission. |
| HR response | `evaluations.respond` | `POST …/hr-response` `{response}` | Once, after a comment. |
| Administration | `performance.manage` | `POST …/reopen` `{reason}` (submitted / excluded, until acknowledged, never in a frozen year → 422), `POST …/reassign` `{evaluator_employee_id}` (draft) | |
| Year summary | the employee, managers, HR (others 404) | `GET employees/{id}/evaluations/summary?year=` | `data: null` until generated. Averages per criterion and overall. Frozen when December is complete (31 January at the latest). |
| Criteria | read: everyone; write: `performance.manage` | `GET evaluation-criteria?include_inactive=1`, `POST evaluation-criteria`, `PATCH evaluation-criteria/{id}` | Apply from the next cycle. |
| Period reports (V57) | `department_reports.view_all` (anyone) or department managers (their subtree) | `GET period-reports?employee_id= \| department_id=&from=&to=`, `GET period-reports/teams`; export `report_period` | Compiled at once from the data (nobody writes it): per employee attendance totals, leave days taken, thank-you letters, warnings (warnings staff only), plus `totals`. At most 366 days. |
| Department reports | `department_reports.view_all` or the department's managers | `GET department-reports`, `GET department-reports/{id}` (no `data` wrapper, V34); manager: `PATCH …/{id}` (notes, draft), `POST …/{id}/refresh`, `POST …/{id}/submit` | Sections are a compiled snapshot, frozen at submit. A department's cycle is complete when its evaluations are done **and** the report is submitted. |
| Cycles (monitor) | `performance.monitor` | `GET performance/cycles`, `GET performance/cycles/{id}` | Per department: evaluations done / total, report status, complete, **Late** flag. |
| Consistency report | `performance.monitor` | `GET performance/consistency?year=&month=` | Per evaluator: `{evaluator, forms, done, completion_rate, uniform_grades}`. Never individual grades. |

Month M is evaluated from the 1st of M+1, within `performance_deadline_working_days` working days; reminders and the
escalation run at the times in settings.

### 6.15 Letters: templates, thank-you letters, warnings

| Screen | Who | Endpoints | Notes / buttons |
|---|---|---|---|
| Letter templates | `letters.templates.manage` (HR) | `GET/POST letter-templates?kind=&is_active=`, `PATCH letter-templates/{id}` | Plain text with `{{placeholders}}`. Kinds: thank_you, warning_note, warning, final_warning, contract_renewal, contract_non_renewal. A new template deactivates the previous active one of its kind. |
| Thank-you letters | drafters (HR, the CEO) and HR: all; the employee: own issued; managers: staff's issued as title + date only | `GET/POST thank-you-letters`, `GET/PATCH thank-you-letters/{id}`, `POST …/cancel`, `POST …/approve`, `POST …/acknowledge`, `POST …/signed-copy`, `GET …/pdf-link` | Statuses: draft, issued, cancelled. **Edit / Cancel**: `thank_you.draft`, draft only. **Approve (= issue)**: the CEO (`thank_you.approve`); a letter **to the CEO** is approved by the **Deputy CEO** (V10). Numbered `TL-YYYY-NNNN`. Nobody drafts or approves their own letter (403). **Acknowledge**: the employee, once issued. Managers never download. |
| Warnings | start: HR (recorded at once) or a manager (recommendation for staff) | `GET/POST warnings`, `GET warnings/{id}`, `POST …/record`, `/dismiss`, `/respond`, `/propose`, `/decide`, `/inform`, `/signed-copy`, `GET …/pdf-link` | `view`: `full` (HR and the decider), `employee`, `recommender` (status and final level). Outside `full`, proposed / approved / rejected show as `under_review` until HR informs. Flow: recommended → HR `record` (or `dismiss` with a reason) → recorded → employee `respond` (3 working days) → awaiting_proposal → HR `propose` → proposed → the **Deputy CEO** `decide` (cases about the Deputy: the **CEO**; HR never decides, V3) → HR `inform` → informed (+ `signed-copy`). Nobody acts on their own case (403). |

### 6.16 Contract renewals

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Renewal cases | `contracts.renewals.manage` (HR) or the decider (`contracts.renewals.decide`: the Deputy CEO; the CEO for cases about the Deputy); managers 403 | `GET contract-renewals?status=`, `GET contract-renewals/{id}`, `POST …/recommend` (HR), `POST …/decide` (decider), `POST …/inform` (HR) | Opened 30 days before a contract ends. Statuses: awaiting_recommendation → awaiting_decision → decided → informed (or cancelled). `decision_due_on` = alert + 5 working days. The subject of a case gets 404 on every renewal endpoint. HR marks "informed" within `contract_renewal_inform_working_days` (default 2) after the decision (V13). |

### 6.17 Accounts, users, roles, settings, audit log

The CEO and the Deputy CEO also read `GET users` and `GET users/{id}`, read-only (name, email, roles, active, last
sign-in, employee number; V24). The Deputy never gets `roles`.

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Settings | view: `settings.manage` or `attendance.manage` | `GET settings`, `PATCH settings` (only the keys to change) | Per-key rights: `weekend_days` → `settings.manage`; attendance keys (`attendance_grace_minutes`, `attendance_lateness_warning_minutes`, `attendance_correction_window_working_days`, `attendance_overtime_threshold_minutes`) → `attendance.manage` or `settings.manage`; performance keys → `performance.manage` or `settings.manage`; complaint keys → the `hr` role. A body with any key you may not change → 403. Adding a weekend day that schedules still use → 422 listing them. |
| Audit log | `audit.view` (HR, system admin) | `GET audit-logs` | Read-only. For readers without HR, personal / free-text / financial / outcome values show as `"[hidden]"` (V11). |
| Users | `roles.manage` (system admin) or `accounts.manage` (HR) | `GET users`, `GET users/{id}`, `POST users` (**the active CEO or an active system admin**, V39; system admin accounts only; a reset link is emailed, no password returned), `POST users/{id}/deactivate`, `/activate`, `/temporary-password` | V7: the CEO's account → only the Deputy CEO; the Deputy CEO's → only the CEO; hr / system_admin accounts → the CEO or the Deputy CEO; other employee accounts → HR; never your own (403). The last active system admin can't be deactivated (422). **Sensitive accounts never get a readable temporary password**: `temporary-password` emails a reset link (`{sent: true}`). |
| Reset requests | the CEO / Deputy CEO (approve) | `GET password-reset-requests`, `POST password-reset-requests/{id}/approve`, `/reject`, `/cancel` | An account without email: the temporary password needs a second person. A request a seat holder may not know about is invisible to them (404). |
| User roles | the CEO, HR (storekeeper only) | `PUT users/{id}/roles` | V6: `ceo`, `deputy_ceo`, `hr`, `system_admin` only by the active CEO; nobody changes their own roles; one CEO and one Deputy CEO at a time, never together with `hr`. Every protected-role change notifies the CEO and the Deputy CEO (V9). |
| Roles and permissions | `roles.manage` | `GET roles`, `GET permissions`, `PUT roles/{role}/permissions` | V8: sensitive permissions, the `system_admin` role and roles the actor may grant → CEO only (403). `GET permissions` is grouped by module and not paginated: `data[] = {module, module_label, permissions[] = {id, name, label, sensitive}}`, already sorted for display. |
| Termination requests | HR (submit), the CEO / Deputy CEO (decide) | `POST employees/{id}/terminate` (202 for protected accounts), `GET termination-requests`, `GET termination-requests/{id}`, `POST termination-requests/{id}/approve`, `/reject` `{note}`, `/cancel` | Show the 202 case as "waiting for approval". Never decided by the subject (V19). |

### 6.18 Clearance

Opened when an employee is terminated: a checklist (custody to return, manual items) and a certificate.
`clearance.manage` is HR's, never on one's own clearance; the CEO / Deputy CEO act only when no other active holder
exists (CLR-C1).

- `GET clearances?status=open|complete|reopened` (newest first), `GET clearances/{id}` (checklist and certificates),
  `GET employees/{id}/clearance` (the latest; 404 when none).
- `POST clearances/{id}/items` adds a manual item; on a complete clearance it becomes `reopened` (a new certificate is
  then needed).
- `POST clearances/{id}/items/{item}/resolve` `{done | not_applicable}`. Custody items close only through the custody
  flows (return by the storekeeper, write-off by HR): 422 here (CLR-C3).
- `POST clearances/{id}/certificate`: 422 while any item is pending. The PDF is archived in the employee file
  (document type `clearance_certificate`); a later certificate supersedes the previous one, which stays.
- HR is reminded of incomplete clearances every `clearance_reminder_working_days` working days.

### 6.19 Circulars

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Inbox / sent / all | recipients; authors (`box=sent`); `circulars.view_all` (`box=all`) | `GET circulars?box=received\|sent\|all&pending_acknowledgment=1` | Withdrawn circulars stay listed (`withdrawn_at`, `withdraw_reason`). |
| Detail | recipients, the author, `circulars.view_all` | `GET circulars/{id}` (records the first read) | `my_receipt: {read_at, acknowledged_at}`. **Acknowledge** `POST …/acknowledge` when `requires_acknowledgment` and not withdrawn. |
| Publish | a manager: `scope=department` + `department_id`; `circulars.publish_org`: `department_heads`, `all_employees`, `departments` + `department_ids[]` | `POST circulars` (multipart with `attachments[]`) | Numbered `CR-YYYY-NNNN`. Recipients frozen at publishing; `department_heads` always requires acknowledgment. No editing. |
| Recipients | the author, `circulars.view_all` | `GET circulars/{id}/recipients?acknowledged=0\|1` | Read and acknowledgment state, `department`, `meta.acknowledged` / `meta.recipients`. |
| Withdraw | the author or `circulars.publish_org` | `POST circulars/{id}/withdraw` `{reason}` | Recipients are notified. |

### 6.20 Memos and issues

| Screen | Who | Endpoints | Notes |
|---|---|---|---|
| Memos | submit: oneself or a manager for staff (`employee_id`); view: employee, submitter, managers, `memos.view_all`, approvers | `GET memos?status=&type=&mine=1`, `POST memos`, `GET memos/{id}`, `POST memos/{id}/withdraw` | Types: `leave` (needs `leave_type_id`, `starts_on`, `ends_on?` or hourly `starts_at` / `ends_at`) and `problem`. Approval: manager → HR. At final approval a leave memo becomes an **approved leave request** (`converted_leave_request_id`); if the leave can't be recorded, the approval fails (422) and the memo stays pending. A problem memo becomes an issue (`converted_issue_id`). Statuses: pending, converted, rejected, cancelled. Numbered `MM-YYYY-NNNN`. |
| Issues | the reporter, their managers, `issues.manage` / `memos.view_all` | `GET issues?status=`, `GET issues/{id}` (with history), `POST issues/{id}/status` `{status, note?}` (`issues.manage`) | open → in_progress → resolved \| closed (open may go straight to resolved / closed); a note is required to close; final states can't change. Numbered `IS-YYYY-NNNN`. |

### 6.21 Incoming and outgoing correspondence (الصادر والوارد)

Numbers `IN-YYYY-NNNN` / `OUT-YYYY-NNNN` (gapless per year and direction). Records are never deleted.

| Who | Can |
|---|---|
| HR (`correspondence.manage`) | register, edit, assign / unassign, reopen, everything below |
| CEO, Deputy CEO | read every letter (no editing) |
| Assignees | read their letters; set status `in_progress` / `closed`, comment, attach |
| Anyone a **confidential** letter concerns | **nothing**: 404 everywhere (list, search, export, files, dashboard), even HR, the CEO or the Deputy |

- `GET correspondence?direction=&status=&assigned=me&q=&year=&overdue=1`, `GET correspondence/{id}`,
  `POST correspondence {direction, letter_date (≤ today), counterparty, subject, summary?, is_confidential, due_on?,
  external_reference?, in_reply_to_id?, concerns: [employee_id]}`, `PATCH correspondence/{id}`,
  `POST …/{id}/assign|unassign {user_ids}`, `POST …/{id}/status {status}`, `POST …/{id}/comments {body}`,
  `POST …/{id}/attachments`, `GET …/{id}/attachments/{a}/link`.
- Statuses: registered → assigned → in_progress → closed. A closed letter is read-only until HR reopens it
  (`status: in_progress`). Buttons from `abilities` (update, assign, set_status, reopen, comment, attach).
- `in_reply_to` / `replies` appear only for letters you can see. `concerns` is shown to HR only.
- Confidential letters' notifications are generic. Assignees are reminded the working day before `due_on`; HR gets
  overdue notices. Dashboard key `letters_overdue` (HR) = `correspondence?overdue=1`. Export key `correspondence`
  (HR, CEO, Deputy).

### 6.22 Training

One record per training (no course catalog). The employee submits their own; HR verifies.

| Who | Can |
|---|---|
| Employee | `POST trainings` (multipart: `course_name`, `provider`, `starts_on`, `ends_on`, `hours` 0.5–500, `certificate?` PDF / JPG / PNG ≤ 10 MB) for themselves; withdraw while under review |
| HR (`training.manage`) | add one for an employee (`employee_id`; it still starts under review), approve, reject with a reason |
| Department head | read its exact department's trainings |
| CEO, Deputy CEO | read everyone's |

- `GET trainings`, `GET trainings/{id}`, `POST trainings/{id}/approve`, `POST trainings/{id}/reject {reason}`,
  `POST trainings/{id}/withdraw`, `GET trainings/{id}/certificate-link`.
- Statuses: under_review, approved, rejected, withdrawn. A rejected record can't be edited; submit a new one. An HR
  member's own training is decided by another HR member (the CEO / Deputy only if none).
- On approval the certificate is archived in the employee file (document type `training_certificate`).
- Errors: deciding without the right → 403; an already decided or withdrawn record → 409; not visible → 404.

### 6.23 Recruitment

Candidates have **no accounts**. HR manages (`recruitment.manage`); the head of the **exact** hiring department sees
that department's candidates (without phone, email or rejection note) and their interview notes. Everyone else: 404.

- `GET candidates?search=&department_id=&stage=`, `GET candidates/{id}`; HR: `POST candidates {full_name, phone?,
  email?, department_id, job_title_id?, source: referral | advert | other}`, `PATCH candidates/{id}`.
- Stages (HR): `POST candidates/{id}/stage {stage, interview_at?, rejection_reason?, rejection_note?}`: new →
  interview (needs `interview_at`, not in the past; may be rescheduled) → accepted / rejected; accepted → rejected;
  rejected is final. Rejecting needs `rejection_reason` (qualifications, experience, salary_expectation,
  position_filled, withdrew, other).
- Notes: `GET/POST candidates/{id}/notes {kind: interview | general, body}`: the head reads and adds interview notes
  only; general notes are HR's.
- CV (HR; PDF ≤ 10 MB): `POST candidates/{id}/cv` (multipart `cv`), `GET candidates/{id}/cv-link`.
- Convert (HR, an accepted candidate, once): `POST candidates/{id}/convert` with the `POST employees` fields the
  candidate doesn't provide → `201 {data: {employee_id, account}}` (show the temporary password once). The candidate
  becomes read-only.
- Six months after rejection the name, contacts, CV and notes are deleted; an anonymous record remains (REC-R7).

---

## 7. Exports

Show "Export" on a list when `GET exports/catalog` lists its key. The catalog entry is
`{key, kind: list | report | workbook, name, formats[], required_filters[]}`. An export returns exactly what that list
shows you: the same scope and masking (restricted leave as "Leave", no salary columns for readers without the
financial view). There is no complaint, audit-log or candidate export.

Keys: `employees`, `attendance_daily`, `attendance_monthly`, `leave_requests`, `leave_balances`, `contracts`,
`requests`, `item_requests`, `custody_employee`, `custody_department`, `evaluation_summaries`, `department_reports`,
`circular_acknowledgments`, `correspondence`, the reports `report_attendance_monthly`, `report_lateness`,
`report_leave_balances`, `report_contracts_ending`, `report_custody`, `report_headcount`, `report_requests`,
`report_evaluation_completion`, `report_complaint_counts`, and the workbooks `store_workbook`, `room_inventory`.

### 7.1 JSON lists, built into a file in the browser (decision V31)

```http
POST /api/v1/exports
{"list": "leave_requests", "format": "json", "filters": {"from": "2026-11-01", "to": "2026-11-30"}}
```

`200 {"data": [[cell, cell, …], …], "columns": [{"key": "employee_number", "label": "Employee number"}, …]}` at once:
every matching row (no pagination), each row a list of cells in the same columns and order as the Excel export, with
**raw** values (numbers stay numbers). `columns` names each cell position, in row order: `key` is stable, `label` is
the column header in the request language (use it as the file's header row). No matches → `data: []`, `columns: []`. No file or export record is
kept; one audit entry records who, the list, the filters and the row count.

- More than `HR_EXPORTS_JSON_MAX_ROWS` rows (default 10,000) → `422` on `filters`
  (`"More than 10,000 rows match these filters. Narrow the filters and try again."`), nothing returned.
- `store_workbook` and `room_inventory` are Excel-only → `422` on `format`. Official PDF and Word documents stay
  backend-generated.

**Formula injection (required).** Before writing any text cell to CSV or Excel, prefix it with `'` when it starts with
`=`, `+`, `-`, `@`, a tab or a carriage return. Numbers stay numbers.

### 7.2 Queued files (xlsx, pdf)

1. `POST exports {"list", "format": "xlsx" | "pdf", "filters"}` → `202 {"data": {"id", "status": "queued"}}`.
2. Poll `GET exports/{id}` (or wait for the "export ready / failed" notification, in-app and push only, no email)
   until `status` is `done` or `failed` (show `error_code` through the `export_error` labels: `forbidden`,
   `invalid_filters`, `row_limit_exceeded`, `timeout`, `internal`). Statuses: queued, running, done, failed, expired.
3. `GET exports/{id}/download-link` → open `url` (5 minutes). `409` while not `done` or after expiry.
4. `GET exports` lists your exports, newest first.

Limits: 50,000 rows per file; files kept 24 hours (then `expired`, and the file link answers 410); two of your exports
run at a time, a third waits in the queue; an export still running after 30 minutes fails with `timeout`. The
requester is re-checked when the job runs and when the file is opened (a deactivated account or a lost permission →
403).

### 7.3 Rate limit

Five exports per user per 10 minutes, **all formats together**; then `429` with `Retry-After`. A JSON request refused
for exceeding the row limit still counts, so repeated oversized requests end in 429: narrow the filters first.

---

## 8. Imports: HR go-live data and the store workbook

Both imports follow one pattern: **template → upload → preview → choices → confirm**, all or nothing.

### 8.1 HR go-live imports (decision V35)

For loading the company's existing employees, opening leave balances and current contracts once, before go-live. HR
only: `hr_imports.manage` (a sensitive permission, granted or removed by the CEO only). Leave requests, complaints,
evaluations and warnings are not imported.

| Step | Call | Notes |
|---|---|---|
| Template | `GET hr-imports/{kind}/template` | `kind` = `employees` \| `opening-balances` \| `contracts`. One sheet (الموظفون / الأرصدة الافتتاحية / العقود) with the Arabic header row the reader expects. Download it fresh; don't cache it. |
| Upload | `POST hr-imports/{kind}` multipart `file` (+ `as_of` `Y-m-d`, required for `opening-balances`) | `202` with the import. A small file is `preview_ready` at once; a large one is `processing`, then ready. `.xlsx` only (checked by content), within `store_import_max_mb` and `store_import_max_rows`; otherwise `422` on `file`. |
| Preview | `GET hr-imports/{id}` | `{id, kind, status, file_name, as_of, summary, preview_ready_at, expires_at, applied_at, rows[], abilities: {choose, confirm}}`; each row `{row, status, errors[{code, params, message}], conflict, choice, values}`. |
| Choices | `PATCH hr-imports/{id}/choices` `{choices: [{row, action: skip \| update}]}` | `skip` fits any row; `update` only a row whose `conflict.updatable` is true (an existing employee number: updates that employee). Returns the rebuilt preview. |
| Confirm | `POST hr-imports/{id}/confirm` | Every row is re-validated against current data. A row in `error` or still `needs_choice` → `422` (errors keyed `rows.<n>`), nothing written. Success: `200 {data: {id, kind, status: "applied", accounts[]}}`. |

Import statuses: `processing`, `preview_ready`, `applied`, `failed`, `expired`. Row statuses: `ok`, `error`,
`needs_choice`, `skipped`. Label them from `GET labels` (`hr_import_status`, `hr_import_row_status`, `hr_import_kind`,
`hr_import_choice`); show `errors[].message` as given (request language).

Rules:
- Only the uploader sees an import (anyone else, or an uploader who lost the permission: 404, as for an unknown id).
- The preview expires 30 minutes after it is ready: `409 {code: "import_expired"}` (upload again). Other 409 codes:
  `import_not_ready`, `import_already_applied`.
- Cells: department by its code, job title by its Arabic name, leave type by its Arabic name, gender / employment and
  contract types by their codes (`male`, `permanent`, `fixed_term`, …), the department-head column نعم / لا, dates
  `Y-m-d`. A formula imports its computed value; a formula without one, or text starting with `=` `+` `-` `@`, is a row
  error. Nobody can import changes to their own record or contract.
- **Employees:** a new number creates the employee; an existing number needs a choice (`skip` or `update`); a row that
  only repeats the stored employee is `skipped` by itself. A login account is created only when the row has
  **بريد الحساب** (account email); that needs the uploader to hold `accounts.manage` (row error `account_not_allowed`
  otherwise), and a terminated employee never gets one (`account_employee_terminated`). The department-head column
  makes the employee head of a department without one and needs `organization.manage` (`manager_not_allowed`); a
  department that already has a head needs a choice (`skip` keeps the head).
- **Opening balances:** `as_of` is the date the balances are valid on; it may be in the future but not before an
  employee's hire date. One row = one active employee and one leave type with a balance; **الرصيد المستحق** (entitled)
  required, **الرصيد المرحّل** (carried over) optional; both ≥ 0 with at most 2 decimals, stored as one opening balance
  (entitled + carried over) for `as_of`'s year. A type already opened for that year: `skip` only (correct it later
  with an adjustment). The same employee and type twice in the file is an error on both rows.
- **Contracts:** current contracts of active employees; `ends_on` required for fixed-term and trainee contracts; no
  overlap with a stored contract or an earlier row. A row repeating a stored contract is `skipped` only for an uploader
  allowed to see salaries; for anyone else any overlap is a conflict (`skip`).
- **One-time passwords.** `data.accounts` in the confirm answer = `[{employee_number, email, temporary_password}]`, one
  entry per **new** account. This is the only time they exist in readable form (the answer is sent with
  `Cache-Control: no-store`): show them to HR once (a dialog to copy or print), never store them (no state cache, local
  storage, logs or analytics), and never fetch them again; no other call returns them. Accounts work at once with these passwords (V36); advise users to change them after
  their first sign-in.
- Once applied, the import keeps only its status and summary: `rows` is empty (the parsed values are deleted).
- Audited as `hr_import.uploaded` and `hr_import.applied` with the kind, file name and row counts; never a cell value.

After the employee import, operations runs `php artisan performance:open-cycle` once so last month's evaluation forms
exist (see `DEPLOYMENT.md`).

### 8.2 Store workbook import (decisions SI-D1–SI-D9)

The company's Excel workbook: sheet **"رصيد المواد"** (items) and **"حركة التسليم"** (handovers). Storekeeper and HR
(`store.import`).

| Step | Endpoint | Notes |
|---|---|---|
| Template | `GET store/imports/template?template=store` (or `template=rooms`, HR only) | The exact headers. |
| Upload | `POST store/imports` multipart `file` (.xlsx), `update_details` (bool), `template=store\|rooms` | `202 {data: {id, status}}`. Above 1,000 rows the preview is built in the background: wait for the `store_import_preview_ready` notification. |
| Preview | `GET store/imports/{id}` | `rows[]`: `{sheet, row, status, messages[{code, params, message}], candidates?}`; row status ok, skipped, error, warning, needs_choice. |
| Choices | `PATCH store/imports/{id}/choices {choices: [{sheet, row, employee_id \| department_id \| room_id \| accept_suggestion: true \| skip: true}]}` | Needed for every `needs_choice` row. A letter-folded name match is only a **suggestion**: show it and let the user accept it. |
| Confirm | `POST store/imports/{id}/confirm` | All or nothing: any `error` row → 422, nothing written. Large files → 202, then `store_import_applied`. |

- Only the uploader sees the preview; it expires 30 minutes after it is ready (409 `import_expired`).
- Re-importing never changes an existing item's stock; with `update_details` it changes descriptive fields only. Rows
  with a **رقم التسليم** (from an export) are skipped as already recorded. Serial-tracked items can't be handed over
  by import; consumables open no custody. Rooms are matched exactly and never created by import.
- Imported handovers are "acknowledged on paper". Each recipient gets **one** `custody_import_summary` notification (a
  department's goes to its head) with a **dispute** action for 14 days: `POST custody/import-disputes {import_id,
  custody_record_ids, reason}`. HR decides (`custody.import_disputes.decide`, never the importer, never one's own):
  `GET custody/import-disputes`, `GET …/{id}`, `POST …/{id}/reject {note}`,
  `POST …/{id}/uphold {note, action: close | transfer, holder_type?, holder_id?}`.
- Export key `store_workbook` produces the same two sheets with المسلّمة and المتبقي computed and رقم التسليم filled, so
  export → edit → re-import works.

---

## 9. Notifications and Web Push

### 9.1 In-app

| Endpoint | Use |
|---|---|
| `GET notifications?unread=1` | List (newest first, paginated). Item: `{id, kind, title, body, subject_type, subject_id, url_path, read_at, created_at}`; texts are in the user's language. |
| `GET notifications/unread-count` | Badge (poll, or refresh on push). |
| `POST notifications/{id}/read` | When opened (404 if not yours). |
| `POST notifications/read-all` | "Mark all as read". |

Every notification is also emailed (when the user has an address) with a button to `{FRONTEND_URL}{url_path}`. The
person who acted is never notified of their own action. Every workflow step notifies: a request received and moved to
the next approver, decisions, delegations, overrides waiting for a second person, letters waiting for approval,
damaged returns, inventory counts completed with differences, handovers unacknowledged after 2 days.

### 9.2 Deep links (`url_path` → screen)

Every path must open a working screen in the client (emailed links open the raw path).

| `url_path` | Screen |
|---|---|
| `/reset-password?token=…&email=…` | Password reset (email) |
| `/auth/confirm-email?token=…` | Email-change confirmation |
| `/requests/{type}/{id}` | Request detail; `type` = `leave_request`, `administrative_need`, `fingerprint_correction`, `item_request`, `memo` |
| `/fault-reports/{id}` | Fault report |
| `/attendance/{employeeId}?date=Y-m-d` | The employee's attendance on that day |
| `/attendance/devices/{id}` | Fingerprint device |
| `/store/requests/{id}` | Item request (store notifications; same screen as `/requests/item_request/{id}`) |
| `/store/imports/{id}` | Store import preview / result |
| `/store/handovers/{id}` | Handover record |
| `/store/items/{id}` | Store item (e.g. stock below minimum) |
| `/custody/employees/{employeeId}` · `/custody/departments/{departmentId}` | Custody of an employee / a department |
| `/custody/counts/{id}` | Inventory count |
| `/custody/imported/{importId}` | Custody imported in my name, with the **Dispute** action |
| `/custody/import-disputes/{id}` | Import dispute (HR decides) |
| `/complaints/{id}` | Complaint |
| `/evaluations/{id}` · `/evaluations?cycle_id=` | Evaluation form / a cycle's evaluations |
| `/performance` · `/performance/cycles/{id}` | Evaluations home / cycle monitor |
| `/department-reports/{id}` · `/department-reports?cycle_id=` | Department report / a cycle's reports |
| `/thank-you-letters/{id}` | Thank-you letter |
| `/warnings/{id}` | Warning case |
| `/contract-renewals/{id}` · `/contract-renewals?status=awaiting_decision` | Renewal case / cases to decide |
| `/profile/contracts` | My contracts (renewal outcome) |
| `/profile` | My profile |
| `/circulars/{id}` | Circular |
| `/issues/{id}` | Issue |
| `/correspondence/{id}` | Letter (confidential: generic text; the screen loads the details) |
| `/clearances/{id}` | Clearance |
| `/users/{id}` · `/roles` | User account (protected role changed) / roles |
| `/password-reset-requests` | Reset requests |
| `/termination-requests` | Protected-account terminations waiting for the CEO / Deputy CEO |
| `/exports` | My exports |

`subject_type` uses the same names: leave_request, administrative_need, fingerprint_correction, item_request, memo,
fault_report, handover, store_item, custody_record, inventory_count, complaint, employee_evaluation, performance_cycle,
department_report, thank_you_letter, warning, circular, contract_renewal_case, issue.

### 9.3 Web Push

1. `GET push/vapid-public-key` → `{enabled, public_key}`. If `enabled` is false (`public_key` null), hide the push
   toggle.
2. Register a service worker; `registration.pushManager.subscribe({userVisibleOnly: true, applicationServerKey:
   public_key})` (convert the base64url key to a `Uint8Array`).
3. `POST push-subscriptions` with `subscription.toJSON()`. Idempotent; an endpoint already registered moves to the
   current user. Only real browser push services are accepted (422 otherwise).
4. On sign-out or when the user turns push off: `DELETE push-subscriptions` (removes only this user's subscription),
   then `subscription.unsubscribe()`.

Push payload: `{id, kind, title, body, url_path}`. Show `title` / `body`; on click open `{FRONTEND_URL}{url_path}`.
Complaint, warning, evaluation and contract-renewal notifications arrive with **`kind: "confidential"`** and a generic
title and body (nothing private on a lock screen); emails for them are generic with an "Open" button. Recruitment push
texts are always generic. **iPhone / iPad:** Web Push works only when the site is added to the Home Screen (web app
manifest and service worker, iOS 16.4+), and the permission prompt must follow a user tap.

---

## 10. Client checklist

- [ ] `Accept-Language` on every request; `Accept: application/json`; credentials on `auth/*`.
- [ ] Access token in memory only; one refresh in flight; retry once after refresh.
- [ ] 401 → refresh once, retry; refresh fails → sign-in.
- [ ] 403 `account_disabled` → sign out; 403
      `signed_link_unusable` → new link.
- [ ] 404 → "not found", never "forbidden"; on a signed file link → ask for a new link.
- [ ] 409 → reload and show the current state (imports, export links, trainings, conversions).
- [ ] 410 → the export expired; request a new one.
- [ ] 422 → field errors next to fields; pseudo-fields and unknown keys as an alert; `code: no_working_day`.
- [ ] 429 → "try again later" (limits in 3.9).
- [ ] 202 → "waiting" states (3.1).
- [ ] Buttons from `abilities`; codes through `GET labels`; missing keys mean "not shown".
- [ ] Every `url_path` in 9.2 routes to a screen.
- [ ] Temporary passwords (new employee, candidate conversion, HR import) shown once and never stored.
- [ ] Spreadsheet cells escaped against formula injection (7.1).
- [ ] Same site as the API in production (the refresh cookie is `SameSite=Strict`).

## Export and import endpoints (reference)

Generated from `php artisan route:list` and the form requests. All paths are under `/api/v1`, need a signed-in user
(`Authorization: Bearer …`) and accept `Accept-Language: ar|en`. A record the caller may not see answers `404`.

### Imports

| Method | Path | What it does | Who | Request | Response |
|---|---|---|---|---|---|
| GET | `store/imports/template?template=store` | Blank store workbook (sheets المواد + التسليم) | `store.import` | query `template` = `store` (default) \| `rooms` | `.xlsx` file (`Cache-Control: no-store`) |
| GET | `store/imports/template?template=rooms` | Blank room inventory workbook (one sheet per room) | `store.import` **and** `inventory.manage` | | `.xlsx` file |
| POST | `store/imports` | Upload a store or rooms workbook; builds the preview | as the template above | multipart `file` (.xlsx, ≤ `store_import_max_mb`), `template` = `store` \| `rooms` (default `store`), `update_details` (bool, optional) | `202 {data: import}` (`status`: `processing` → `preview_ready`) |
| GET | `store/imports/{import}` | Preview: per-row status, errors, candidates | the uploader only | | `{data: import}` with `rows[]` (`status`: `ok` / `error` / `needs_choice` / `skipped`) |
| PATCH | `store/imports/{import}/choices` | Resolve rows (pick an employee / department / room, accept a suggestion, skip) | the uploader | `{choices: [{sheet, row, employee_id?, department_id?, room_id?, accept_suggestion?, skip?}]}` (`sheet` = `items` \| `handovers` \| a room sheet number) | the rebuilt preview |
| POST | `store/imports/{import}/confirm` | Apply all or nothing | the uploader | | `200 {data: import}` (large files: `202`, then the `store_import_applied` notification); any `error` / `needs_choice` row → `422` |
| GET | `hr-imports/{kind}/template` | Blank HR template (`kind` = `employees` \| `opening-balances` \| `contracts`) | `hr_imports.manage` | | `.xlsx` file |
| POST | `hr-imports/{kind}` | Upload; builds the preview | `hr_imports.manage` | multipart `file` (.xlsx); `as_of` (`Y-m-d`) **required** for `opening-balances`, not allowed otherwise | `202 {data: import}` |
| GET | `hr-imports/{import}` | Preview | the uploader | | `{data: {id, kind, status, file_name, as_of, summary, preview_ready_at, expires_at, applied_at, rows[], abilities}}`; `rows` is empty once applied |
| PATCH | `hr-imports/{import}/choices` | Resolve rows | the uploader | `{choices: [{row, action: skip \| update}]}` (`update` only for an existing employee number) | the rebuilt preview |
| POST | `hr-imports/{import}/confirm` | Apply all or nothing | the uploader | | `200 {data: {id, kind, status: "applied", accounts: [{employee_number, email, temporary_password}]}}` (passwords shown once); `422` for any `error` / `needs_choice` row; `409` `import_expired` / `import_not_ready` / `import_already_applied` |
| POST | `custody/import-disputes` | An employee disputes custody lines an import put in their name | the recipient | `{import_id, custody_record_ids: [uuid…], reason}` | `201 {data: dispute}` |
| GET | `custody/import-disputes`, `custody/import-disputes/{id}` | List / show disputes | the disputer; `custody.import_disputes.decide` | | page / `{data: dispute}` |
| POST | `custody/import-disputes/{id}/uphold` | Uphold a dispute (correct the custody) | `custody.import_disputes.decide` | `{note, action: close \| transfer, holder_type, holder_id}` (holder fields only for `transfer`) | `{data: dispute}` |
| POST | `custody/import-disputes/{id}/reject` | Reject a dispute | `custody.import_disputes.decide` | `{note}` | `{data: dispute}` |
| POST | `attendance/imports` | Import a fingerprint log file | `attendance.manage` | multipart `file` | `201 {data: batch}` (counts: imported / duplicate / unmatched / invalid) |
| GET | `attendance/imports`, `attendance/imports/{batch}` | Import history | `attendance.manage` | | page / `{data: batch}` |

### Exports

| Method | Path | What it does | Who | Request | Response |
|---|---|---|---|---|---|
| GET | `exports/catalog` | The lists **this user** may export, with formats and required filters | any employee account | | `{data: [{key, kind: list \| report, name, formats[], required_filters[]}]}` |
| POST | `exports` | **JSON** list export: rows at once | as the list (below) | `{list, format: "json", filters: {…}}` | `200 {data: [[cell…]…], columns: [{key, label}]}`; > 10,000 rows → `422` on `filters`; 5 exports / 10 min / user (all formats) → `429` |
| POST | `exports` | **xlsx / pdf** file export (queued) | as the list | `{list, format: "xlsx" \| "pdf", filters}` | `202 {data: {id, status: "queued"}}`; then poll |
| GET | `exports`, `exports/{export}` | Your exports and their status (`queued` / `processing` / `ready` / `failed` / `expired`) | the requester | | page / `{data: export}` |
| GET | `exports/{export}/download-link` | 5-minute signed link to a `ready` file | the requester | | `{data: {url, expires_at}}`; open `url` at once |

**Lists** (`list` values). A user may export a list when they may open it in the app (same scope and masking) and
have an employee record; `GET exports/catalog` returns exactly the ones available to the caller.

| `list` | Formats | Required filters | Source |
|---|---|---|---|
| `employees` | json, xlsx, pdf | – | `GET employees` |
| `attendance_daily`, `attendance_monthly` | json, xlsx, pdf | – (`employee_id` optional) | attendance views |
| `leave_requests` | json, xlsx, pdf | – | `GET leave-requests` |
| `leave_balances`, `contracts` | json, xlsx, pdf | – (`employee_id` optional) | balances / contracts |
| `requests` | json, xlsx, pdf | – | `GET requests/feed` |
| `item_requests` | json, xlsx, pdf | – | `GET item-requests` |
| `custody_employee` | json, xlsx, pdf | `employee_id` | `GET employees/{id}/custody` |
| `custody_department` | json, xlsx, pdf | `department_id` | `GET departments/{id}/custody` |
| `evaluation_summaries` | json, xlsx, pdf | `employee_id` | `GET employees/{id}/evaluations/summary` |
| `department_reports` | json, xlsx, pdf | – | `GET department-reports` |
| `circular_acknowledgments` | json, xlsx, pdf | `circular_id` | `GET circulars/{id}/recipients` |
| `correspondence` | json, xlsx, pdf | – | register; HR, the CEO and the Deputy only |
| `report_attendance_monthly`, `report_lateness`, `report_leave_balances`, `report_contracts_ending`, `report_custody`, `report_headcount`, `report_requests`, `report_evaluation_completion`, `report_complaint_counts` | json, xlsx, pdf | report filters (e.g. `year`, `month`, `days`) | reports built from the lists above |
| `store_workbook` | **xlsx only** (json → `422`) | – | the whole store in the import layout; `store.import` |
| `room_inventory` | **xlsx only** (json → `422`) | – | one sheet per room in the paper form's layout; users with a room in scope |

### Other files

| Method | Path | File | Who |
|---|---|---|---|
| GET | `inventory-counts/{count}/pdf-link`, `…/docx-link` | Room count form (PDF / Word, Arabic) | the room's viewers |
| GET | `handovers/{handover}/print`, `…/print-link` | Printable handover (HTML) | parties of the handover |
| GET | `thank-you-letters/{letter}/pdf-link`, `warnings/{warning}/pdf-link` | Letter PDFs (Arabic) | as the letter |
| GET | `contracts/{contract}/file` | Contract file | as the contract |
| GET | `documents/{document}/download`, `attachments/{attachment}/download`, `complaints/{c}/attachments/{a}/download`, `candidates/{candidate}/cv-file` | Documents and attachments | as the record |

Every `…-link` / `…/download` answers `{data: {url, expires_at}}` with a 5-minute signed URL bound to the caller; open it
immediately (`Cache-Control: no-store`), never store it.
