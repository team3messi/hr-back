# Frontend coverage checklist

What hr-front **must** have, taken from the backend code on 2026-11-23 (notification senders, response codes, routes,
upload rules, config). One line per item; tick it when the frontend handles it. Details: `FRONTEND_HANDOFF.md`,
`FRONTEND_GUIDE.md`, `API_CHANGELOG.md`, `docs/openapi.json`.

## 1. Routes the backend links to (emails and notifications)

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

### Paths hr-front doesn't route yet (from its `LAUNCH_READINESS.md`, 2026-11-23)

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

## 2. Special responses the UI must handle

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

## 3. Per account type (from `FRONTEND_HANDOFF.md`)

Show buttons from `abilities` on each record, never from roles.

- [ ] **Employee:** dashboard · my attendance + corrections · my leave + balances · my requests (feed) · my documents and contracts · my custody · my evaluations (acknowledge, comment) · my letters · circulars (acknowledge) · complaints (file, follow) · memos · fault reports · notifications · my profile (`me/photo`, `me/profile`).
- [ ] **Department head:** + approvals inbox · team attendance (`attendance/department` range, status) · leave calendar · team evaluations + department report · warning recommendations · team custody / counts · delegations · `approvals/pending?overdue=1`.
- [ ] **HR:** + employees admin (create with contract, terminate) · contracts (`GET contracts`) · organization · schedules, holidays, overrides (approve / reject / withdraw) · attendance admin (imports, unmatched, devices, quarantine release / void) · leave admin · store and custody admin · warnings and renewals (prepare) · thank-you drafts · circulars · clearances · exports and reports · settings · audit log · reset requests.
- [ ] **CEO:** dashboard · employees + attendance (read) · very confidential complaints + delegations · thank-you approvals · decisions about the Deputy · protected terminations · account roles (read-only account view) · reset approvals · pending devices / overrides to approve.
- [ ] **Deputy CEO:** dashboard · warning + renewal decisions (case salary) · evaluation monitor · complaints against the CEO · complaint counts + access-log oversight (filters, summary) · protected terminations · reset approvals · pending devices / overrides to approve.
- [ ] **System admin:** settings · ordinary permissions · audit log (values hidden). No "my …" screens (`employee: null`).
- [ ] **Storekeeper:** store catalog + stock · requests ready to hand over · handovers · custody records and returns.

## 4. Files

- [ ] Uploads: `pdf, jpg, jpeg, png`, max **10 MB** (documents, contract files, request / leave / circular / memo / complaint attachments, handover scans; memos up to 5 files).
- [ ] Photos: `jpg, jpeg, png`, max **2 MB**, must be a real image (`employees/{id}/photo`, `me/photo`).
- [ ] Attendance import: ZKTeco attlog or CSV, max **5 MB**.
- [ ] Downloads: always ask for a signed link (`…/download`, `…/download-link`, `…/pdf-link`, `print-link`) and open the returned `url` (5 minutes, bound to you); never build file URLs; never cache them.
- [ ] Print views: handover print via `GET handovers/{id}/print-link` → open `url` in a new tab.
- [ ] Exports: `xlsx` or `pdf` from `exports/{id}/download-link`.

## 5. Settings the frontend depends on

- [ ] Time zone **Asia/Baghdad** (`APP_TIMEZONE`): dates are `Y-m-d`, date-times ISO 8601; don't convert work days.
- [ ] Language: send `Accept-Language: ar` (default) or `en`; `PATCH auth/me/locale` saves the user's choice for emails / notifications.
- [ ] Web Push: `GET push/vapid-public-key` → `{enabled, public_key}`; hide push when `enabled` is false; iPhone: only from the Home Screen (manifest + service worker).
- [ ] Same site for the frontend and the API in production (the refresh cookie is `SameSite=Strict`); keep the access token in memory only.
- [ ] Every `/api/*` answer is JSON; still send `Accept: application/json`.
