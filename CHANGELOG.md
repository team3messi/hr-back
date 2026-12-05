# Changelog

Changes to the `/api/v1` contract that the frontend must follow, newest first. Breaking changes are marked. The complete
reference is the OpenAPI document `docs/openapi.json`, also browsable under `/docs` (not in production).


## 2026-12-05: Custody return proof is optional (V60)

- `POST custody/{id}/return`: `file` is now optional (it was required). When sent it is still validated (PDF, JPG or PNG, max 10 MB) and stored with the return.

## 2026-12-05: Period reports of an employee or a team (V57)

- New `GET period-reports?employee_id= | department_id=&from=&to=` (Y-m-d, at most 366 days) → `{data: {from, to, days,
  subject, includes_warnings, employees: [...], totals}}`: per employee the attendance totals, `leave_days`,
  `thank_you_letters` and (warnings staff only) `warnings`. `department_reports.view_all` reads anyone, managers their
  subtree; out of scope → 422 on the id (like an unknown id); others 403.
- New `GET period-reports/teams` → the departments the reader may pick.
- New export `report_period` (filters `employee_id` or `department_id`, `from`, `to`; xlsx / pdf).

## 2026-12-05: Editable employment / contract types (V52)

- ⚠ `employment_type` and contract `type` are no longer a fixed enum: they are codes of the new list. Do not hard-code
  the four former values.
- **New `GET employment-types`** (any account), `POST` / `PATCH {id}` / `DELETE {id}` (`settings.manage`). `POST`
  needs `name_ar` and `copy_leave_from`; `DELETE` answers `{data: {deleted}}` (`false` = a used type was only
  cancelled). Names are also in `GET labels` (`employment_type`).

## 2026-12-02: Recording an employee's existing custody (V54)

- New: `POST employees/{id}/custody/registrations` (HR, `inventory.manage`) `{given_on?, lines: [{item_id | item_name,
  quantity, condition: new | used | damaged, serial?, notes?}]}` → `201 {data: handover}` (`kind: registration`, no
  stock movement). The employee acknowledges it with the usual `POST handovers/{id}/acknowledge`. 422: oneself
  (`employee`), an employee who left (`employee`), `given_on` in the future or before the hire date.
## 2026-12-02: Annual leave at 2 days a month and the year-end choice (V53)

- Annual leave accrues 2 days a month (24 a year); 2026 is corrected by one `adjustment` entry per employee
  (reason starting `V53:`).
- Balances: new `paid_out` (days of a closed year taken as a payout); `remaining` = … − forfeited − **paid_out** −
  moved_to_next_year …. Balance history may show the new ledger kind `payout`.
- New: `GET employees/{id}/leave-year-end` (rows per annual type: `year`, `leave_type`, `choice` or null,
  `remaining`, `opens_on`, `closes_on`, `can_choose`), `PUT employees/{id}/leave-year-end/{leave_type_id}`
  `{choice: carry_over | payout}` (the employee, December only; 200), `GET leave-payouts?status=&year=`,
  `POST leave-payouts/{id}/approve` `{note?}`, `POST leave-payouts/{id}/reject` `{note}` (`leave_balances.manage`,
  never one's own: 403 `own_record`).
- Behaviour change: `leave:carry-over` now carries over only when the employee chose it; otherwise the remaining
  days become a pending payout.

## 2026-11-29: The first HR member from the server (V52, no contract change)

- New server command `php artisan identity:create-first-hr`: on a fresh install it creates the first HR member (the
  department and job title when missing, the employee and an account with the `hr` role) and prints a one-time
  password once. It refuses as soon as any account holds `hr`. Audited. No API change.
- README: a server installation section (summary of `docs/DEPLOYMENT.md`).

## 2026-11-29: The G-41 refusal says why (no contract change)

- `PATCH employees/{id}` changing the email of a sensitive account (CEO, Deputy, HR, system admin) still answers 403,
  now with the reason in `message` (`identity.sensitive_email_server_only`) instead of the generic refusal.

## 2026-11-29: A terminated employee's contract ends (V51, no contract change)

- Terminating an employee sets `ends_on` of their contract in force to the termination date, so it no longer reads as
  in force in `contracts` lists. Earlier terminations were fixed by a migration. Fields and shapes are unchanged.

## 2026-11-28: HR registers their own room (V50, no contract change)

- `POST rooms/{id}/registrations` no longer answers 422 `room` (handover to self) when the HR member registering
  heads the room's department. Other handovers are unchanged.

## 2026-11-28: An open count picks up new custody (V49, no contract change)

- Shared custody added to a room or department while its count is open now joins that count as a line; a count
  opened on an empty room is no longer stuck empty. Fields and shapes are unchanged.

## 2026-11-28: More exportable lists (V50, additive)

- `GET exports/catalog` and `POST exports` accept 18 new `list` keys: `trainings`, `warnings`, `memos`, `circulars`,
  `thank_you_letters`, `fault_reports`, `administrative_needs`, `termination_requests`, `clearances`,
  `contract_renewals`, `evaluations`, `store_items`, `handovers`, `custody_records`, `custody_returns`,
  `inventory_counts`, `holidays`, `departments`. Same formats, filters and limits as the other lists; the catalog shows
  each viewer only the lists their own route answers.

## 2026-11-28: Fill an inventory count from a file (V49, additive)

- **New `POST inventory-counts/{id}/import`** (`inventory.conduct`, multipart `file`: .xlsx, .docx or a text PDF, up to
  10 MB). Fills the lines of an OPEN count from the file's table; the count stays open. Response: the count plus
  `meta.import` = `{file, rows_read, rows_matched, unmatched[], warnings[], not_in_file[]}` (each unmatched / warning:
  `{row, item, reason, message}`). `422` on `file` (unreadable, scanned PDF, no matching row) or `count` (not open).
- **`files`** on the count (`id, name, format, size, rows_read, rows_matched, uploaded_at`) and **`GET
  inventory-counts/{id}/files/{file_id}`** to download the original file.

## 2026-11-28: Annual leave carries over in full (V48, no contract change)

- On 1 January every unused annual-leave day moves to the new year, even one or two; nothing is forfeited. The annual
  type's `carry_over_max` is now `366` instead of `10`. Fields and shapes are unchanged.

## 2026-11-28: My home in one call (V45, additive)

- **New `GET me/home`**: the signed-in employee's home. `data` holds parts, each exactly the `data` of its own endpoint
  for you and absent when that endpoint refuses you: `profile`, `leave_balances`, `attendance_month`, `schedule`,
  `evaluations`, `evaluation_summary`, `warnings`, `thank_you_letters`, `circulars`, `circulars_pending`, `memos`,
  `leave_requests`, `trainings`, `custody`, `contracts`, `unread_notifications`. `meta.totals` gives each list part's
  full count. `404` for an account without an employee record.

## 2026-11-25: HR members' own requests are approved at once (V44)

- ⚠ A leave request, administrative need, fingerprint correction, item request or memo of an active HR member is
  `approved` as soon as it is submitted: the earlier steps are `skipped` with `skip_reason: "hr_auto_approved"`, the
  last step is `approved` with the HR member as `decided_by`. Nothing waits in another HR member's or the Deputy's
  inbox. Show such requests as approved; no other contract change.

## 2026-11-25: Opening quantity when adding a store item (V43, additive)

- **`POST store/items`** accepts optional `initial_quantity` (and `initial_serial_numbers` for serial-tracked items):
  the item is created and the quantity put in stock in one step, or nothing is saved (`422` on
  `initial_quantity` / `initial_serial_numbers`). A receipt for the storekeeper, an adjustment in for HR. Sending a
  quantity also needs `store.receive_stock` or `store.adjust_stock` (`403`).

## 2026-11-25: Evaluation average (V42, additive)

- **`average`** on every evaluation (list rows and detail): the mean of the grades (1–5, two decimals) once
  `submitted` or `acknowledged`; `null` for a draft or an excluded form. The employee record shows the mean of these
  as a star rating.

## 2026-11-25: Add an evaluation at any time (V41, additive)

- **New `POST employees/{id}/evaluations {year, month}`**: HR (`performance.manage`) or one of the employee's managers
  opens the employee's draft form for that month (this month or earlier). `201` with the evaluation (same shape as
  `GET evaluations/{id}`); `422` when it already exists, for a future month, a final year, no criteria, the CEO / Deputy
  CEO; `403` for oneself or without the right; `404` outside your scope. Show an "add evaluation" button on the
  employee record to HR and the employee's managers.

## 2026-11-25: A sensitive role grant keeps the password (V40)

- **`PUT users/{id}/roles`** (and `identity:grant-role`): granting `ceo`, `deputy_ceo`, `hr` or `system_admin` now only
  signs the account out on every device. The password is no longer replaced and no reset link is sent: the holder
  signs in again with the same password.

## 2026-11-25: The system admin creates system admin accounts (V39, additive)

- **`POST users`** now also accepts an active system admin (before: the active CEO only). Still `roles: ["system_admin"]`
  only (`422` otherwise), no password in the answer. Show the "add user" button to `system_admin` as well as `ceo`.

## 2026-11-25: Inventory counts without review (V38)

- ⚠ **No review step:** submitting a count (`POST inventory-counts/{id}/submit`) is final; the status goes
  `open → completed` (`submitted` and `reviewed` no longer occur). Nothing is applied to custody or stock; the count
  shows its differences, and HR gets a notice when a completed count differs.
- ⚠ **`POST inventory-counts/{id}/review`** is removed: always `410 Gone`. Hide the Review button.
- **New permission `inventory.conduct`** (HR by default, not sensitive): see, fill and submit any room or department
  count. The follow-up person, the department's managers and the room's responsible person keep counting their own.
- **`POST inventory-counts {room_id | department_id}`** (`inventory.conduct`): open a count now (due today).
  `201`; `403`; `409 {code: "count_already_open"}` when one is already open for that room / department's room-less
  custody; `422` for an inactive room, both or neither target, or a department with no shared custody outside rooms.
- Unchanged: schedules, rooms and the follow-up person stay with `inventory.manage`.

## 2026-11-25: Approvals inbox summary (additive)

- **`GET approvals/inbox`** rows also carry `step_id`, `request_type`, `subject_id`, `reference`, `title` (request
  language), `requester {employee_id, name, department {id, name}}`, `submitted_at`, `step {position, kind, label}` and
  `status`, for leave, item requests, administrative needs, fingerprint corrections and memos; every existing field is
  kept. `meta.counts_by_type` gives the per-type totals of the whole inbox. Filter `?request_type=` (alias `type`).

## 2026-11-25: Running without email (client decision V37)

- **`MAIL_ENABLED`** (default `false`): no email is sent or queued; in-app notifications still go out. Email stays
  built; set the `MAIL_*` settings and `MAIL_ENABLED=true` to turn it on.
- ⚠ **`POST auth/forgot-password`** with email off answers `422` on `email` with "contact HR" (the same for every
  address).
- **Resets without email:** HR resetting a used ordinary account goes through the two-person request (approved by the
  CEO / Deputy CEO, one-time password shown once); sensitive accounts are reset on the server with
  `php artisan identity:reset-password {email}`.
- **Email changes by HR** apply at once when email is off (audited; the account is signed out everywhere).
- **`hr:production-check`** accepts email off; with email on it still requires a delivering mailer.

## 2026-11-25: No forced password change (client decision V36)

- ⚠ **No forced change at first sign-in:** new accounts (created by HR, by a temporary password or a password-reset
  approval, by the go-live import, and the first administrator) work at once with the password they were given. The
  `403 {code: "password_change_required"}` answer no longer exists.
- **`GET auth/me`:** `must_change_password` is kept for compatibility but is **always `false`** (deprecated; it will
  be removed in a later version).
- Unchanged: `POST auth/change-password`, and the refusal of known default passwords.

## 2026-11-25: Final security review fixes (⚠ 404 on actions of hidden records)

- ⚠ **Hidden records answer 404 on every route**, not only on `GET`: actions on a leave request, item request, handover
  (incl. `print` / `print-link`), administrative need, fault report, fingerprint correction, memo, issue, custody
  record or clearance the caller may not see, and approving / rejecting a step of such a request, answer `404`. `403`
  stays for a visible record whose action the caller may not take; `422` for state.
- **HR go-live imports:** new row errors `account_not_allowed` (creating an account needs `accounts.manage`),
  `account_employee_terminated`, `manager_not_allowed` (the department-head column needs `organization.manage`). An
  applied import keeps only its status and summary (`rows` is empty). A row repeating a stored contract is `skipped`
  only for an uploader allowed to see salaries; otherwise it is a conflict.
- **Passwords:** a known default password (e.g. `password1`, `12345678`) is refused wherever a password is chosen
  (`422` on `password`).
- **Headers:** API responses carry `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer` and
  `X-Frame-Options: DENY`; authenticated file downloads are `Cache-Control: no-store`; printable handover pages carry a
  Content-Security-Policy.
- **Complaints:** a complaint the Deputy CEO filed or is a party to is not moved to the Deputy when the CEO seat changes
  (decision V30).
- **Production check:** also requires a `Secure` refresh cookie and `https://` frontend / CORS origins.

## 2026-11-25: Repository cleanup for delivery

- **JSON exports:** the `200` answer of `POST exports {format: "json"}` also carries `columns: [{key, label}]`, one entry
  per cell position in row order, `label` in the request language (additive).
- **Errors:** the default `401` and `429` messages follow `Accept-Language` (Arabic with `ar`).
- **Demo data removed:** the demo organization, the demo accounts and `php artisan hr:demo-reset` are no longer part of
  the project (the last version that has them is tagged `demo-data-final`). `php artisan hr:production-check` now fails
  when any active account uses a known default password.
- **Documentation:** `docs/API.md` replaces the frontend guide (errors with examples, exports, imports);
  `docs/DEPLOYMENT.md`, `README.md` and `.env.example` rewritten.

## 2026-11-25: End-to-end check fixes (⚠ 403 → 404 on hidden records)

- ⚠ **Hidden records answer 404:** `GET` of a record the viewer may not see now answers 404 (was 403) on
  `leave-requests/{id}`, `administrative-needs/{id}`, `attendance/corrections/{id}`, `memos/{id}`, `issues/{id}`,
  `fault-reports/{id}`, `custody/{id}`, `handovers/{id}`, `item-requests/{id}`, `clearances/{id}`, as everywhere else.
  403 stays for a visible record whose action the viewer may not take.
- **Names in the request language:** circular authors, clearance / warning / thank-you letter employees, inventory-count
  signers, recruitment note authors and training employees were always Arabic; they now follow `Accept-Language`.
- **Evaluations:** the CEO and the Deputy CEO receive no monthly evaluation form (decision M11). A cycle opened before the
  go-live employee import is filled once employees exist.
- **Validation:** a very large number sent where a date is compared (before / after today or another field) answers 422
  instead of 500.

## 2026-11-24: HR go-live imports (additive)

- **New:** `hr-imports` for loading existing employees, opening leave balances and current contracts from a workbook
  (docs/API.md §3.23): `GET hr-imports/{kind}/template`, `POST hr-imports/{kind}`, `GET hr-imports/{id}`,
  `PATCH hr-imports/{id}/choices`, `POST hr-imports/{id}/confirm`. Preview with per-row errors and choices (skip, or
  update an existing employee); all or nothing on confirm; values only, never formulas; the store import's file limits.
- **Permission:** `hr_imports.manage`, held by HR by default; sensitive (only the CEO may grant or remove it).
- **Accounts:** a new login account is created only for a row with an account email; its temporary password is in the
  confirm answer's `data.accounts` ONCE (never stored, never shown again) and must be changed at first sign-in.
- **Audit:** `hr_import.uploaded` and `hr_import.applied` (kind, file name, row counts; never a cell value).
- **Labels:** `hr_import_kind`, `hr_import_status`, `hr_import_row_status`, `hr_import_choice`; the module tag `HR imports`.

## 2026-11-24: Notifications for every workflow step, documentation (additive)

- **New notifications** (in-app and email, in each recipient's language, linked to the record; never sent to the person
  who acted):
  - a request is received (to the requester) and moves to the next approver (to the requester and the employee it was
    submitted for), for every request type;
  - a schedule override waits for a second person (to everyone who may approve it), and is approved, rejected or
    withdrawn (to the requester);
  - a delegation is created or revoked (to the delegate, and to the delegator when someone else acted);
  - a thank-you letter draft waits for approval (to the CEO; the Deputy CEO for a letter to the CEO);
  - a damaged custody return waits for a decision (to those who may decide) and is decided (to the holder);
  - a department inventory count is submitted (to the reviewers);
  - a store handover is still unacknowledged after 2 days (to the receiver; daily `store:handover-reminders` at 09:00).
- **Permissions:** `training.manage` is now sensitive (only the CEO may grant or remove it): it opens every employee's
  training records and certificate files.
- **JSON exports:** a request refused for exceeding the row limit now counts against the 5-per-10-minutes export limit,
  so repeated oversized requests end in 429; narrow the filters first.
- **Documentation:** one shared 404 response for every route with an id; more response shapes typed (Complaints,
  Training, Exports, Workflow, Performance and others). A single department report is answered without the `data`
  wrapper; this is now documented as it is.

## 2026-11-24: Permissions catalog grouped by module (⚠ breaking for GET permissions)

- ⚠ **`GET permissions`:** no longer paginated (no `meta` / `links`; `per_page` is ignored). It answers
  `{"data": [{"module", "module_label", "permissions": [{"id", "name", "label", "sensitive"}]}]}`: one group per module
  (the part of the name before the first dot), modules sorted by `module_label`, permissions by `label`, both names in
  the request language from the labels dictionary. `sensitive: true` marks the permissions only the CEO may grant or
  remove (V8). Access is unchanged (`roles.manage` or the active CEO).

## 2026-11-24: JSON list exports, names next to ids, labels dictionary (additive)

- **JSON list exports (V31):** `POST exports {"format": "json", …}` answers `200 {"data": [rows]}` at once: the same
  columns, order, access rules, filters and rate limit (5 per 10 minutes, all formats) as the Excel export, raw values
  (escape `=` `+` `-` `@` tab and carriage return with `'` before writing a spreadsheet). More than
  `HR_EXPORTS_JSON_MAX_ROWS` rows (default 10,000) → 422 on `filters`; `store_workbook` and `room_inventory` stay
  Excel-only (422 on `format`). One audit entry per export; no file is stored. Excel / PDF exports are unchanged (202).
- **Names next to ids:** list and detail responses now carry small summaries next to the existing `*_id` fields, e.g.
  contracts `employee {id, name, employee_number, department {id, name}}` and `created_by {id, name}`;
  `submitted_by`, `decided_by`, `approved_by`, `handled_by`, `item {id, code, name}`, `room {id, name}`, … across
  attendance, schedules, letters, leave, memos, requests, store, custody, documents, employees, identity and approvals.
  A summary the viewer may not open is `null`. Restricted views (e.g. a warning recommender's view) are unchanged.
- **New `GET labels`** (any signed-in user, same body for everyone): `{"data": {"<group>": {"<code>": "<phrase>"}}}` for
  every code the API returns (statuses, kinds, levels, types, conditions, units, request types, audit actions …) plus
  `roles`, `permissions` and `modules` (the permission prefix), in the request language (`Accept-Language: ar`, else
  English). Codes with dots keep them (`permissions["employees.view_all"]`). Cache it per language; it changes only
  with a deploy.
- **`GET permissions`:** `label` now comes from the same dictionary, so every permission has a real name in both
  languages (33 of 58 showed a raw key before, L-V32a).
- **Fixes:** sending a list where text is expected now answers 422 instead of 500 (change password, letter templates,
  circulars); `POST evaluation-criteria` returns `is_active` as stored (`true` by default; was `null`).
- **Documentation:** more response shapes and error statuses typed in `docs/openapi.json` (Identity, Employees, Leave,
  Memos, Requests, Store, Performance, Custody, Documents and others).

## 2026-11-24: Frontend QA fixes (additive)

- **Leave balances:** every balance also returns `pending` (days held by pending requests; same as `reserved`) and
  `remaining` (same as `available`), next to `carried_over`, `adjustments` and `used`:
  remaining = opening + accrued + granted + carried_over − forfeited − moved_to_next_year + adjustments − used − pending.
  `remaining` may exceed `entitlement` (carry-over up to 10 days plus this year's accrual). The demo seed now carries last
  year's leave through the real year-end carry-over (capped at 10 days) instead of random opening balances.
- **Arabic errors:** with `Accept-Language: ar`, the default 403 and every validation message are Arabic, including
  field names, the "(and N more errors)" line and words such as "today". The default 403 message in English is now
  "You are not allowed to do this.".
- **Production check:** `php artisan hr:production-check` also fails unless `APP_ENV` is exactly `production`.
- **Demo seed:** every demo employee has an English `full_name_en`, and every `*.manager` account heads its own
  department (run `php artisan hr:demo-reset` to get the current demo data; the command and the demo data were removed later, see the 2026-11-25 cleanup entry).

## 2026-11-24: English default, HR-owned approvals, no complaints against the CEO (⚠ breaking for clients without Accept-Language)

- ⚠ **Language (V28):** the API answers in **English by default**; send `Accept-Language: ar` on every request for
  Arabic. Validation, auth and business errors follow the request. Emails and notifications follow each user's saved
  language; PDF and Word documents are always Arabic. JSON keeps Arabic as UTF-8 (no `\u` escapes).
- **Not found:** a missing or hidden record answers `404 {"message": "The requested item was not found."}` (translated),
  never a model name or id.
- ⚠ **Approvals (V29):** HR owns every approval of leave, administrative needs, fingerprint corrections, store items and
  memos. Employee → own department manager → HR. A manager's own request, or a department without a manager, skips the
  manager step (`status: skipped`, `skip_reason: no_department_manager`). An HR member's own request goes to another HR
  member (the Deputy CEO only when none is available). The CEO and the Deputy never receive these steps; overdue manager
  steps escalate to HR. `PUT approval-chains/{id}/steps` refuses `ceo` / `deputy_ceo` (422); a CEO / Deputy delegate is
  refused (422).
- ⚠ **Complaints (V30):** the CEO cannot be named as the accused, directly or through a department the CEO manages:
  `POST complaints` and `POST complaints/level-preview` answer 422 on `accused.N.id`; `GET complaints/accused-options`
  never offers them. The CEO's own complaint against HR is shown as handled by the Deputy CEO.
- **Responses:** `old_values` / `new_values` (audit log) and `summary` (store imports) are always an object or null:
  empty is now `{}` (was `[]`). `POST rooms` returns `is_active` as stored (true by default; was `null`).
- **Documentation:** error statuses (403 / 404 / 409 / 410 / 422 / 429), 201 / 202 answers and PATCH on update routes are
  now documented; nested lists are typed. Regenerate the client from `docs/openapi.json`; TypeScript types and Zod
  schemas: `composer docs:types`.

## 2026-11-23: Integration fixes for hr-front (mostly additive; one refusal)

- **CEO and Deputy CEO read the account list (V24):** `GET users` and `GET users/{id}` answer them with the read-only
  executive row `{id, view: "executive", name, email, is_active, last_login_at, roles, employee: {id, employee_number}
  | null, abilities}` for every account (no secrets). Granting protected roles stays CEO-only: use `abilities.roles`.
- **Storekeeper recipient picker (V25):** new `GET store/recipients?search=` (storekeeper: `store.handover` or
  `custody.manage`) → `{data: [{id, name, employee_number, department: {id, name}}]}`, active employees only, at most
  50, the caller excluded. Use it for direct handovers and custody transfers instead of `GET employees`.
- **System document types:** `GET document-types` rows gain `is_system`. ⚠ Uploading into a system type
  (`POST employees/{id}/documents`) and choosing one as a leave type's attachment type now answer 422
  (`documents.system_type`); hide those types in pickers.
- **Schedule overrides:** the OpenAPI document now shows the real shapes `departments: [{id, name}]` and
  `employees: [{id, employee_number, full_name_ar, full_name_en}]` (unchanged on the wire).
- **Deploy:** `php artisan identity:sync-role-defaults` after `migrate` (V26, see `docs/DEPLOYMENT.md`).

## 2026-11-23: Store workbook import, rooms, correspondence, recruitment, training (additive)

Details and screens: `docs/API.md` §3.18–§3.22. Every new endpoint is in `docs/openapi.json`.

- **Store workbook (§3.18):** `POST store/imports` (+ `GET …/{id}`, `PATCH …/{id}/choices`, `POST …/{id}/confirm`),
  `GET store/imports/template?template=store|rooms`; disputes `custody/import-disputes` (+ reject / uphold); export key
  `store_workbook`; notification kinds `store_import_preview_ready`, `store_import_applied`, `custody_import_summary`,
  `custody_import_dispute_*`. New permissions `store.import`, `custody.import_disputes.decide`; settings
  `store_import_max_mb`, `store_import_max_rows`.
- **Rooms (§3.19):** `rooms`, `rooms/{id}/custody`, `rooms/{id}/registrations`, `custody/{id}/split`, `room_id` on
  department handovers, transfers, schedules and `PATCH employees/{id}`; room counts (`conditions` parts, signed submit
  `{password}`, `pdf-link`, `docx-link`); import `template=rooms`; export key `room_inventory`. Custody records gain
  `room_id`, `condition`, `serial`, `notes`; `EmployeeResource.room` (when visible).
- **Correspondence (§3.20):** `correspondence` (+ assign / unassign / status / comments / attachments); export key
  `correspondence`; dashboard key `letters_overdue` (HR); kind `correspondence_assigned` (+ reminders). Permission
  `correspondence.manage`.
- **Recruitment (§3.22):** `candidates` (+ stage, notes, cv, cv-link, convert); permission `recruitment.manage`.
- **Training (§3.21):** `trainings` (+ approve / reject / withdraw / certificate-link); document type
  `training_certificate`; permission `training.manage`.

## 2026-11-23: Custody handover issuer (additive)

- Custody records: `handover.handed_over_by` (`{id, name}` of the user who handed the item over, or `null` for old
  rows) and `handover.handed_over_at`, wherever the record shows its `handover`.

## 2026-11-23: Frontend requests

Additive unless marked ⚠.
- New: `GET employees/options`, `GET employees/{id}/overview`, `POST me/photo`, `PATCH me/profile`,
  `GET termination-requests/{id}`, `GET complaint-access-logs/summary`.
- Changed: `POST auth/confirm-email` answers `{data: {code, email_masked}, message}`; `POST employees` accepts an optional
  `contract` block; access-log filters `from` / `to` / `action`; administrative needs `search` / `from` / `to`; circular
  recipients `department` + `meta.acknowledged` / `meta.recipients`; quarantined punches `employee` / `device`; memo rows
  `employee.department`; renewal case detail `current_salary` for HR (with financial view).
- ⚠ One leave-type shape everywhere: `{id, code, name, unit}` or masked `{id: null, code: null, name: "Leave", unit}`;
  the leave calendar returned `null` and request-history memo rows returned a **string** before.
- ⚠ Photo uploads (`employees/{id}/photo`, `me/photo`) must be real images (dimensions checked).
- Every write documents its request body in the OpenAPI.
- Every `/api/*` request answers JSON (401 / 403 / 404 / 405 / 422 / 429 …) whatever the `Accept` header; a guest without
  `Accept: application/json` got a 500 before (OBS-1).

## 2026-11-22: Dashboard, custody clearance, employment-type filters (additive)

| Endpoint | Who | Notes |
|---|---|---|
| `GET dashboard` | everyone | `{data: {widgets: [{key, kind: count\|value\|grouped, value, link?, entries?, as_of}]}}`; keys fixed per account type (union for several roles); every count = the `meta.total` of its `link` (a page-paginated list, opened as you); grouped widgets carry `entries` (each with its own link); `my_leave_balance` / `my_attendance_today` are values without a link; no restricted leave type or salary anywhere; the system admin gets `[]`. Cached ≤ 60 s per user; a rights change is never served stale. |
| `GET clearances?status=`, `GET clearances/{id}`, `GET employees/{id}/clearance` | HR (`clearance.manage`), never one's own; the CEO / Deputy only when no other HR member is active | `{id, status: open\|complete\|reopened, items[{id, kind, title, status, subject_id, abilities.resolve}], certificates[{id, document_id, supersedes_id}], abilities{add_item, issue_certificate}}`. Opened at termination (protected terminations: after approval); the employee's own pending requests are cancelled and listed as done items (memo-created issues and fault reports stay open). |
| `POST clearances/{id}/items {title, note}`, `POST clearances/{id}/items/{item}/resolve {status, note}`, `POST clearances/{id}/certificate` | same | Custody, follower and evaluator items close only through their own flows (manual resolve → 422); the certificate (PDF, archived as a `clearance_certificate` document) is refused while any item is pending (422); a later item reopens the clearance and a new certificate supersedes the old one. |
| `GET approvals/pending?overdue=1` | a department head (its subtree), `requests.view_all` (all) | Pending approval steps past their deadline; never your own requests; no leave type or reason. |
| Filters | — | `employment_type` (permanent \| fixed_term \| part_time \| trainee) on employees, attendance/department, attendance/monthly, leave-requests, leave-balances, contracts and the employee reports / exports; `status` on attendance/department and contract-renewals; `approver_kind` (person \| role:<role>) on approvals/inbox. All only narrow; invalid → 422. |
| `DELETE documents/{id}` | — | **422** `documents.system_type_locked` for any document of a coded system type (archived letters, warnings, contract letters, clearance certificates), for everyone. |

New setting `clearance_reminder_working_days` (default 3): HR is reminded until a clearance is complete.

## 2026-11-22: Abilities, salary, requests feed, exports, reports, security hardening (mostly additive; BREAKING notes first)

Contracts: `docs/openapi.json`; screens per account: `FRONTEND_HANDOFF.md`; regenerate the client from
`docs/openapi.json` (every schema is now typed; one tag per module).

### BREAKING
- **`GET users/{id}`** answers **404** (not 403) to anyone not allowed to view that account.
- **Signed file links** carry an opaque signed `pw` parameter and die when the requester's password changes, the account
  is disabled or must change its password: **404** on documents, request attachments, employee photos, contract files,
  complaint attachments and letter PDFs; **403** `code: signed_link_unusable` on export files and handover prints.
  Always open the `url` the API returns; ask for a new link when it fails.
- **Sessions** end **90 days** after the password login, however often they're used (the 30-day inactivity rule stays):
  `POST auth/refresh` → 401, back to login.
- **Emails** are stored trimmed and lower-cased and are unique ignoring case (422 on a case variant).
- **Complaints:** `related_complaint_id` is `null` unless you may see that complaint; filing is limited to 10 per hour
  and messages / attachments to 30 per hour per user (**429**); `complaint_ref` in access-log rows may be `null`
  (delegation rows).
- **Push subscriptions:** only the browser vendors' push services are accepted (FCM, Mozilla, Apple, Windows), HTTPS 443;
  anything else → 422 on `endpoint`.
- **Schedule overrides:** `DELETE` may answer **202** (pending deletion) and `PATCH` may answer **202** (pending edit);
  see below.
- **Reset requests:** a request is invisible (404) to a CEO / Deputy who is a party to an open complaint of that
  employee; when both seat holders are parties, or the other seat is vacant, it stays `pending` with no reason shown.

### New endpoints
| Endpoint | Who | Notes |
|---|---|---|
| `GET requests/feed?scope=mine\|team\|awaiting_me` | everyone with an employee record | Leave, administrative needs, fingerprint corrections, item requests, memos, fault reports in one list; cursor (`meta.next_cursor`), no totals; `type`, `status`, `from`, `to`, `employee_id` only narrow. `team` = the departments you head, plus each type whose view-all permission you hold; the CEO / Deputy never get company-wide rows (M-9). |
| `GET contracts?status=&ends_before=&employment_type=` | HR | All contracts; `status` active \| upcoming \| ended; HR may `sort=salary\|-salary`, `salary_min`, `salary_max`. |
| `GET exports/catalog` | everyone | The lists and reports you may export (`kind`, `formats`, `required_filters`); the system admin gets `[]`. |
| `POST exports {list, format: xlsx\|pdf, filters}` | per list | **202** `{data:{id, status:"queued"}}`; unknown list (incl. complaints, audit log) → 422 `list`; a list you may not open → 403; a filter the list doesn't accept, or invalid → 422 `filters.<key>`; 6th request in 10 min → 429. |
| `GET exports`, `GET exports/{id}` | the requester | `status` queued → running → done \| failed (`error_code` forbidden \| invalid_filters \| row_limit_exceeded \| timeout \| internal) → expired (24 h); others' → 404. |
| `GET exports/{id}/download-link`, `GET exports/{id}/file` (signed) | the requester | `{url, expires_at}` (5 min; 409 unless done); the file re-checks that you still see every exported row (else 403); expired → 410. |
| `GET handovers/{id}/print-link` → `print-file` (signed) | who may view the handover | Open in a new tab without a token (5 min). |
| `POST schedule-overrides/{id}/approve` | another HR member / the CEO / the Deputy | Now approves a pending create, a pending edit or a pending deletion. |
| `POST schedule-overrides/{id}/reject {note}` · `POST schedule-overrides/{id}/withdraw` | reject: an approver (never the requester); withdraw: the requester | Discards only the pending part: a never-applied pending create is deleted (200 `{data: null}`), a pending edit's proposal or a pending deletion is cleared (200 with the applied version). 403 wrong person, 422 nothing pending / missing note. Flags `reject`, `withdraw`. |

### Changed endpoints
| Endpoint | Change |
|---|---|
| `GET attendance/department` | `from` + `to` (≤ 93 days, else 422 `to`), `employee_id` (narrows only); `date` still works, not together with `from`/`to`; range rows carry `days` (date order) instead of `day`. |
| Schedule overrides | Any override covering a past date, or today after a target's workday started (judged on the base schedule) → 202 pending. `PATCH` of an applied override that needs a second person → **202** `changes_pending: true` + `pending_changes` (the top-level fields stay the applied version until approved). `DELETE` → 204, or **202** `deletion_pending: true` (it keeps applying until approved). PATCH/DELETE during a pending deletion, or DELETE during pending changes → 422. |
| `GET schedule-overrides`, `GET attendance/devices` | The CEO / Deputy now get 200 with only what waits for their approval (approve only). |
| `GET users/{id}` | The CEO / Deputy see, read-only, exactly the accounts they may act on (V6 / V7): `{id, view:"executive", email, roles, is_active, last_login_at, abilities}`. |
| `GET attendance/quarantined-punches` | `meta.offline_period` is always present (`null` without `device_id`). |
| `GET employees/{id}/request-history`, the feed | A malformed `cursor` → 422. |
| `POST schedule-overrides`, `POST circulars` | `employee_ids` / `department_ids` capped at 1000. |
| Item requests | `number` `IR-YYYY-NNNN`, also on the handover print. |
| Circular lists | `my_receipt` is now filled on `box=sent` / `all` too. |
| Delegations | Naming yourself delegate of another manager → 422 `delegate_employee_id`. |
| Change / reset password | Passwords longer than 72 bytes → 422. |
| `employees.employee_number` | Can't contain `@` (it would collide with an email login). |

### `abilities` on every record (F3)
Every record resource (and list row) carries `abilities: {action: bool}`: `true` ⇔ calling that action now, with a
valid body, succeeds. It never depends on the body and never reveals a record you can't see. Names: the last path
segment of the action route (hyphens → underscores); `PATCH` on the record → `update`, `DELETE` → `delete`, `GET` of a
sub-resource → `view_<name>`. The full table is in `FRONTEND_HANDOFF.md`.

### Salary (F6)
- `contracts.salary` and `employees.current_salary` (the contract in force today): string decimal in IQD
  (`"1500000.00"`) or `null`; **absent** (key missing) for everyone except the employee themself and HR.
- HR writes `salary` on contract create / edit, never on their own contract (403; another HR member, or the CEO / Deputy
  when no other HR member is active).
- Salary sort / filter → 422 for anyone who can't see salaries.
- Renewal and termination cases: the decider sees `current_salary` (renewals also HR's `proposed_salary`) **on that
  case only, while it awaits their decision**; every view is audited. `POST contract-renewals/{id}/recommend` takes
  `proposed_salary`. Notes that contain the employee's salary figure → 422.

### Multi-view resources: `view`
`AttachmentResource` `full` | exactly `{id, restricted: true, view: "restricted"}`; `ThankYouLetterResource`
`summary` | `full`; `UserResource` `full` | `executive`; `WarningResource` `full` | `employee` | `recommender`;
`POST users/{id}/temporary-password` 200: `{data:{view:"link_sent", sent:true}}` or `view: "temporary_password"`.
Complaints use `viewer_role` (handler | complainant | disclosed).

### Exports and reports
Always queued; at most 2 running per user (a 3rd waits); 50,000 rows max; files kept 24 h; a run over 30 min fails
(`timeout`). Values in the request language; cells starting with `= + - @`, tab or CR are prefixed with `'`.
Notifications `export_ready` / `export_failed` (in-app + push, no email, no link in the payload; open `/exports`).
List keys: `employees`, `attendance_daily`, `attendance_monthly`, `leave_requests`, `leave_balances`, `contracts`,
`requests`, `item_requests`, `custody_employee` (`filters.employee_id`), `custody_department`
(`filters.department_id`), `evaluation_summaries`, `department_reports`, `circular_acknowledgments`
(`filters.circular_id`). Reports: `report_attendance_monthly`, `report_lateness`, `report_leave_balances`,
`report_contracts_ending` (`filters.days` 1–365), `report_custody`, `report_headcount`, `report_requests`,
`report_evaluation_completion` (Deputy CEO), `report_complaint_counts` (Deputy CEO, numbers only). No complaint export,
no audit-log export.

### Notifications
Confidential kinds (complaints, warnings, evaluations, contract renewals) send generic emails and lock-screen texts.
**iPhone / iPad:** Web Push works only when the site is added to the Home Screen (web app manifest + service worker,
iOS 16.4+), and permission must be asked from a user tap.

## 2026-11-21: Security review fixes (BREAKING)

These are **API and behaviour changes the frontend must handle**. Most of them are new refusals (403 / 404 / 422),
new "pending" answers (**202**) where a second person must approve, and a few new endpoints and fields.

| Area | Change |
|---|---|
| Auth | `login` answers 429 after 30 failures per minute per IP (IPv6 per /64); `change-password` is throttled. New `POST auth/confirm-email {token}`. `GET auth/me` and the login response carry `data.security_notice` (`reset_requested_by`, `reset_approved_by`, `reset_at`, `recent_logins[]`) after an approved no-email reset. Reset links are blocked for 72 h after an email change. |
| Accounts | `POST users/{id}/temporary-password`: a used account gets an emailed link (no plaintext); a no-email ordinary account gets **202** with a pending request; a sensitive no-email account gets 422. New `GET password-reset-requests`, `POST password-reset-requests/{id}/approve` (one-time password, `Cache-Control: no-store`), `…/reject`, `…/cancel`. A sensitive role grant rotates the password and signs the account out (the holder must use the reset link). |
| Employees | An email change is **pending** until the new address confirms (the old address is notified). Sensitive accounts' email: 403 (server command `identity:change-email`). A first email on a used account answers **202** `kind: first_email`. Clearing an email: 422 `identity.account_email_required`. `POST employees` requires an email. HR's own records (contract, job, department, hire date, fingerprint, custody, leave, punches): 403. Moving an employee into one's own reach: 403/422. |
| Roles and organization | Seat roles (ceo, deputy_ceo) are refused by the API (422). System admin can't be combined with hr, ceo or deputy_ceo. Storekeeper is granted by HR or the CEO only. `organization.manage` and `attendance.devices` are sensitive. Nobody appoints themselves manager. |
| Settings | `complaints_escalation_user_id`: CEO or Deputy only; it must hold hr and is cleared when hr is removed. |
| Leave | For managers, restricted types (sick, maternity) appear as plain leave (`leave_type` masked) in the list, detail, balances, history, quote, request history, department report and notifications, and a restricted type filter is ignored. Shortening a leave into the past: 422. A past holiday no longer auto-refunds. |
| Complaints | Number format: random reference (e.g. `CMP-XXXX-XXXX`). A Deputy CEO inside HR shows `forced_reason: deputy_ceo` (not `administration_hr_staff`). The level may rise on forward, escalation or reroute. Manager changes reroute open complaints to HR. Complaint features need `HR_COMPLAINTS_KEY` (or `_FILE`). |
| Evaluations | The consistency report has no `grade_distribution` (`uniform_grades` flag instead). Reassignment is limited to managers up the tree or HR. |
| Attendance | `/iclock` answers 404 unless `HR_DEVICE_PUSH_ENABLED=true`. Device allow-lists take single addresses only. Devices carry `approval_status` and need `POST attendance/devices/{id}/approve` by a second person. New quarantine endpoints: `GET attendance/quarantined-punches` (`meta.offline_period`), `POST …/{punch}/release`, `…/void`, `POST …/release-batch`. Punches carry `is_quarantined` and `quarantine_reason` (`backdated`, `future`, `device_pending`). An import of one's own PIN is marked invalid (`own_punch`). |
| Schedule overrides | **Any** override covering a past date (company-wide, departments or named employees; also an edit that moves one into the past or changes its targets / schedule) answers **202** pending and has no effect until `POST schedule-overrides/{id}/approve` by a second person (403 for the requester); `approval_status`. Future-only overrides apply at once. Self or own-subtree targets: 403/422. |
| Store and letters | HR hands over only when no storekeeper is active (never to itself). A warning's recommender can't decide it. |
| Platform | All UUIDs are lower-cased at the boundary (no response change). New deploy check `php artisan hr:production-check`; new env `HR_COMPLAINTS_KEY` / `HR_COMPLAINTS_KEY_FILE` and `HR_DEVICE_PUSH_ENABLED`. |

## What to do in the UI

- **Handle 202 "pending"** answers as "waiting for approval" (resets of accounts without email, first email of a used
  account, past schedule overrides) and show who must approve.
- **Email changes:** after saving, show "a confirmation link was sent to the new address"; build the page at
  `/auth/confirm-email?token=…` that calls `POST /api/v1/auth/confirm-email`.
- **Security notice:** if `data.security_notice` is present after login, show it (who requested / approved the reset,
  recent logins) until the user changes their password.
- **Masked leave types:** managers may receive `leave_type` with `id: null` and the name "Leave"; never try to resolve it.
- **Devices and quarantine:** a device list badge for `approval_status: pending` with an Approve button (hidden for its
  registrant); a quarantine review screen with single and batch release and the offline period.
- **Never cache** responses that contain a one-time password (`Cache-Control: no-store`); show it once.
- Keep the **access token in memory only**; the refresh cookie needs the frontend and API on the **same site** in
  production.
- Still waiting from you: `npm audit` output, the list of `dangerouslySetInnerHTML` / `innerHTML` / `v-html` uses, and
  where the token is stored.

## 2026-11-21: Role model v2: executive seats and termination requests (BREAKING)

### Roles
- **Removed:** `owner`, `administration`, `auditor`.
  - `administration` holders were migrated to **`hr`**. Administration & HR is ONE role (PDF "الإدارة والموارد البشرية").
  - The owner's complaint duties (complaints against the CEO, access-log oversight) go to the **Deputy CEO** (V2, V15).
  - The auditor's views (monthly complaint counts, evaluation consistency / cycles) go to the **Deputy CEO** (V4).
- **Roles now:** `employee`, `hr`, `ceo`, `deputy_ceo`, `system_admin`, `storekeeper` (optional).
  Department manager is still derived (`auth/me.managed_department_ids`).
- **Executive seats (V20):** at most one active `ceo` and one active `deputy_ceo`, never the same person, and never
  together with `hr` (database-enforced). Seats are assigned on the server (`identity:grant-role` / `identity:revoke-role`).
  A **vacant** seat leaves the cases that need it pending; they are never handed to the other seat.

### Renamed values
| Where | Before | After |
|---|---|---|
| Complaint `channel` | `administration`, `owner` | `hr`, `deputy_ceo` (also `department_manager`, `ceo`) |
| Complaint `level` / `minimum_level` | `owner` | `ceo_accused` (against the CEO or the CEO's office; handled by the Deputy CEO alone) |
| Approval chain role steps | `administration` | `hr` |
| Consistency report evaluator `type` | `administration` | unchanged (`administration` = forms evaluated by Administration & HR) |

### Changed / renamed endpoints
| Endpoint | Change |
|---|---|
| `GET complaints/stats/auditor` | **Renamed** `GET complaints/stats/monthly`; `deputy_ceo` only. Same body; complaints the Deputy CEO is party to are excluded; `ceo_accused` is not counted as overdue. |
| `GET complaint-access-logs` | `deputy_ceo` only (was owner). For complaints the reader doesn't handle, each entry has `complaint_id: null` and an opaque, stable `complaint_ref` (32 hex chars; no time or order), `meta: {}`, and `action` is only `viewed` (any read) or `updated` (any write). The complainant, accused and disclosed people appear only as `actor: complainant / accused / disclosed` (`user_id`, `user_name`, `ip_address` null). Complaints where the Deputy CEO is a party never appear. Actors: an access by the complaint's **assigned handler at that moment** shows as `actor: assigned_handler` (no name, role or id); anyone else is named with a new `user_role` field (V23). Filter `complaint_ref` (from an earlier listing); **`complaint_id` and `user_id` are no longer filters**. An unknown and a real reference answer the same way. |
| `GET complaints/{id}/access-log` | Current handlers **only** (the oversight reader no longer uses it). Entries now also carry `complaint_ref`. |
| Complaint access-log `action` | New values `listed` (the complaint appeared in a list the user read) and `attachments_listed`. |
| `POST complaint-delegations` | `channel` must be `ceo`; only the CEO. Delegating to the Deputy CEO → 422 on `delegate_user_id`. A CEO delegate never sees complaints against the CEO or the Deputy CEO. |
| `POST employees/{id}/terminate` | For an employee whose account holds `hr`, `system_admin`, `ceo` or `deputy_ceo`, nothing is terminated yet: returns **202** with a pending termination request (V19). Ordinary employees: unchanged (200). |
| `PATCH employees/{id}` (`email`) | When the account is sensitive (`ceo`, `deputy_ceo`, `hr`, `system_admin`), changing the email needs the V7 account right (403 otherwise). |
| `PUT users/{id}/roles` | V6: `ceo`, `deputy_ceo`, `hr`, `system_admin` only by the active CEO; nobody changes the roles of their own account; `storekeeper` by HR (`roles.grant_storekeeper`), the system admin or the CEO. Business-rule violations → 422 on `roles`. |
| `POST users/{id}/deactivate`, `/activate`, `/temporary-password` | V7: the CEO's account only by the Deputy CEO; the Deputy CEO's only by the CEO; `hr` / `system_admin` accounts by the CEO or the Deputy CEO; other employees by HR; never your own (403). The last active system admin can't be deactivated (422); a CEO / Deputy whose account is disabled leaves the seat vacant (V20a). **For sensitive accounts `temporary-password` returns `{data: {sent: true}}`: a reset link is emailed to the account itself, no password is ever returned** (422 without an email). |
| `POST users` | **Only the active CEO**, and only with `roles: [system_admin]` (accounts without an employee). Response 201 + `meta.reset_link_sent`; no password in the body. |
| `PUT roles/{role}/permissions` | V8: the system admin edits ordinary permissions only. Sensitive permissions (see `Permission::SENSITIVE`, now incl. `approval_chains.manage`, `attendance.manage`, `leave.record_any_date`, `delegations.manage`), the `system_admin` role and any role the actor may grant need the CEO (403). |
| `GET audit-logs` | V11: values of personal, free-text, financial and outcome fields (incl. warning level / decision, renewal decision, leave type, `name`) show as `"[hidden]"` unless the reader holds `hr`. |

### New endpoints
| Endpoint | Who | Notes |
|---|---|---|
| `GET termination-requests` | HR (`employees.manage`), the CEO, the Deputy CEO | Newest first; a request about the reader is never listed. |
| `POST termination-requests/{id}/approve` | The CEO or the Deputy CEO (the CEO's by the Deputy, the Deputy's by the CEO; never one's own) | Runs the termination and closes the account (every session revoked). |
| `POST termination-requests/{id}/reject` `{note}` | Same deciders | |
| `POST termination-requests/{id}/cancel` | The requester | |

### Rules the frontend sees
- **Decisions (V3, V18):** HR proposes, the **Deputy CEO** decides warnings (`warnings.decide`) and contract renewals
  (`contracts.renewals.decide`). For cases about the Deputy CEO the **CEO** decides; about the CEO, the Deputy CEO. HR
  never finalizes; nobody decides their own case (403).
- **Thank-you letters (V10):** drafted by HR or the CEO (`thank_you.draft`), issued by the CEO (`thank_you.approve`);
  a letter **to the CEO** is approved by the **Deputy CEO**. Managers see only that a letter was issued (no download).
- **Complaints (V2, V16, V17, V20):**
  - against the CEO / the CEO's office → `ceo_accused`, the Deputy CEO alone;
  - against the Deputy CEO → very confidential, the CEO alone (never a CEO delegate);
  - naming both, or the Deputy CEO also concerned → 422 (`accused`: "contact management directly");
  - a vacant seat → filed and waiting (no handler); the new holder gets one "needs attention" notice per waiting complaint;
  - normal complaints never reach the CEO / Deputy through the manager chain (→ HR);
  - no eligible HR handler (V22) → the complaint waits in the HR channel (the HR director is alerted, kind `complaint_unhandled`); `complaints.no_handler` no longer happens for normal / confidential complaints;
  - HR staff inside an accused manager's subtree don't see that complaint;
  - HR accounts without an employee record never handle complaints.
- **Manager away (V12):** managers on leave keep their approval steps (no automatic re-routing); only reminders →
  escalation or a delegate move them. `workflow:reroute-absent` was removed.
- **New settings (`GET/PATCH settings`):**
  - `performance_comment_window_working_days` (default 5)
  - `performance_acknowledgment_reminder_working_days` (2)
  - `performance_reminder_time` ('09:00')
  - `performance_escalation_time` ('09:30')
  - `circular_reminder_interval_working_days` (2)
  - `contract_renewal_inform_working_days` (2, V13: HR reminded daily when late; the decider told once overdue).
  - Editable with `settings.manage` or the matching module permission.
- **Seats need a person (V20b):** `ceo` / `deputy_ceo` only on accounts linked to an active employee, unique per employee; every role except `system_admin` needs an employee-linked account; `storekeeper` never with a sensitive role; the permissions of the `ceo` / `deputy_ceo` roles and the seat-bound permissions (`warnings.decide`, `contracts.renewals.decide`, `performance.monitor`, `thank_you.approve`) can't be changed through the API; nobody edits a role they hold.
- **Renewals:** the subject of a case gets **404** on every renewal endpoint; `inform_due_on` is new.
- **On behalf (PDF §7-6):** the employee is notified when someone submits a request for them (kind `approval.submitted_on_behalf`).
- **File links:** download-link endpoints answer 404 for unknown and forbidden ids alike; a forged signature answers 403 for real and unknown ids alike; every download re-checks access.
- **Leave memos** are refused for medical leave types (use a regular leave request).
- **Notifications (V9):** every sensitive role / account / permission / temporary-password change notifies the CEO and
  the Deputy CEO (`identity.*` kinds).

## 2026-11-21: Endpoint gaps closed (PDF §1 files, accounts, custody, warnings)

New endpoints only (nothing changed or removed). Details in `docs/API.md` and `docs/openapi.json`.

| Endpoint | Who | Notes |
|---|---|---|
| `GET approvals/decisions` (`request_type`, `decision`, `from`, `to`, `user_id` \| `employee_id`) | Own; others for `requests.view_all` or a manager above that person | The approvals / rejections a user made (incl. as delegate). Notes only for the decider and `requests.view_all`. |
| `GET employees/{id}/request-history` (`type[]`, `status`, `from`, `to`, `per_page`, `cursor`) | The employee, their managers, `requests.view_all`; per-type viewers see only their types; others 404 | One cursor-paginated timeline of 7 request types (never complaints, reasons or attachments). |
| `GET memos?employee_id=` | Within what you already see | New filter. |
| `GET users/{id}` · `POST users/{id}/deactivate` · `POST users/{id}/activate` | HR (employee accounts), system admin (others), **only the owner** for ceo/owner accounts; never yourself | Disabling logs out everywhere; never the last active system admin / owner; a terminated employee's account can't be re-enabled. |
| `GET custody` · `GET custody/{id}` · `GET custody-returns` (`status=pending_decision\|decided`) | `custody.view_all`; detail also for the holder and their managers; returns also `custody.write_off` | The damaged-returns queue for Administration (oldest first). |
| `POST warnings/{id}/dismiss` `{reason}` | HR (`warnings.manage`) | Only a manager's recommendation still `recommended`; new status `dismissed`; the manager is notified, the employee never sees it. |

## 2026-11-20: Contracts, letters, warnings, circulars, memos (new endpoints)

All under `/api/v1`, Bearer token. Full shapes in `docs/openapi.json`. Numbers are per year: `TL-` thank-you, `WR-` warnings,
`CR-` circulars, `MM-` memos, `IS-` issues, `CL-` contract letters.

| Area | Endpoints | Who | Notes |
|---|---|---|---|
| Letter templates | `GET/POST letter-templates` · `PATCH letter-templates/{id}` | `letters.templates.manage` (hr) | Plain text with `{{placeholders}}` of the kind; creating one deactivates the previous active template of that kind; issued letters keep their frozen text. |
| Thank-you letters | `GET/POST thank-you-letters` · `GET/PATCH thank-you-letters/{id}` · `POST …/{id}/cancel` · `/approve` · `/acknowledge` · `/signed-copy` · `GET …/{id}/pdf-link` | Draft/edit/cancel: `thank_you.draft` (administration, ceo). Approve = issue: `thank_you.approve` (ceo); a letter TO the CEO is approved by the owner. Nobody drafts or approves a letter for themselves (403). Acknowledge: the employee. | Approve numbers it, freezes the text, archives the PDF into the employee file and notifies the employee. Managers see only title + date of their staff's issued letters. `pdf-link` returns a 5-minute signed URL (drafts are watermarked). |
| Warnings | `GET/POST warnings` · `GET warnings/{id}` · `POST …/{id}/record` · `/respond` · `/propose` · `/decide` · `/inform` · `/signed-copy` · `GET …/{id}/pdf-link` | Start: hr (recorded at once) or a manager (a recommendation for staff of their subtree). Record/propose/inform/signed copy: `warnings.manage` (hr). Decide: `warnings.decide` (administration). Respond: the employee. | The employee has 3 working days to respond (text + optional file). Approval numbers it. The employee never sees the evidence files or HR's proposal; decision and level stay hidden ('under_review') until HR informs. The recommending manager sees status + final level only; the archived copy is hidden from managers. Nobody acts on their own case (403). |
| Contract renewals | `GET contract-renewals` (`?status`) · `GET contract-renewals/{id}` · `POST …/{id}/recommend` `{recommendation: renew\|not_renew, notes?}` · `POST …/{id}/decide` `{decision, note?}` · `POST …/{id}/inform` `{note?, new_contract_id?, generate_letter?}` | List/show: `contracts.renewals.manage` (hr) or `contracts.renewals.decide` (administration). Recommend/inform: hr. Decide: administration. **Never on one's own case (403).** Managers: 403. | Cases are opened by a daily job 30 days before a contract ends. `status`: `awaiting_recommendation → awaiting_decision → decided → informed` (or `cancelled` when the employee leaves, the contract is deleted or already renewed). `decision_due_on` = alert + 5 working days. `new_contract_id` must be a later contract of the same employee (record it first with the existing contracts endpoint). `generate_letter` archives a numbered PDF; `letter_document_id` points to it. |
| Circulars | `GET circulars` (`box=received\|sent\|all`, `pending_acknowledgment=1`) · `POST circulars` · `GET circulars/{id}` · `POST …/{id}/acknowledge` · `POST …/{id}/withdraw` `{reason}` · `GET …/{id}/recipients` (`acknowledged=0\|1`) | Publish `scope=department` + `department_id`: a manager of that department. `department_heads` / `all_employees` / `departments` + `department_ids[]`: `circulars.publish_org` (administration). View: recipients, the author, `circulars.view_all` (administration, hr). Withdraw: the author or `circulars.publish_org`. Recipients list: the author or `circulars.view_all`. | Multipart when sending `attachments[]`. Recipients are frozen at publishing (active employees of the subtree(s), never the author). `department_heads` always requires acknowledgment. `GET circulars/{id}` records my first read; `my_receipt: {read_at, acknowledged_at}` (null when I'm not a recipient). No editing; a withdrawn circular stays listed with `withdrawn_at` + `withdraw_reason` and can't be acknowledged. Unknown scope for a non-organizational publisher → 403. |
| Memos | `GET memos` (`status`, `type`, `mine=1`) · `POST memos` · `GET memos/{id}` · `POST memos/{id}/withdraw` | Submit: oneself, or a manager for staff of their subtree (`employee_id`). View: the employee, the submitter, their managers, `memos.view_all` (administration, hr) and the approvers. Decisions: `POST approval-steps/{id}/approve\|reject` (manager → administration). | `type: leave` requires `leave_type_id`, `starts_on` (+ `ends_on`, or `starts_at`/`ends_at` for hourly). At final approval a leave memo becomes an **approved** leave request (`converted_leave_request_id`); if the leave can't be recorded (balance, overlap…) the approval fails with 422 and the memo stays pending. A problem memo becomes an issue (`converted_issue_id`). `status`: pending, converted, rejected, cancelled. |
| Issues | `GET issues` (`status`) · `GET issues/{id}` (+ `history`) · `POST issues/{id}/status` `{status, note?}` | View: the reporter, their managers, `issues.manage` / `memos.view_all`. Change status: `issues.manage` (administration). | `open → in_progress → resolved \| closed` (open may go straight to resolved/closed); final states can't change; `note` required to close. |

**New notification deep links:** `/circulars/{id}`, `/contract-renewals/{id}`, `/profile/contracts` (renewal decision
for the employee), `/issues/{id}`, `/requests/memo/{id}` (memo approvals, via the generic workflow notifications).

## 2026-11-20: Evaluations, department reports, reminders (new endpoints)

| Area | Endpoints | Who | Notes |
|---|---|---|---|
| Criteria | `GET evaluation-criteria` (`include_inactive=1`) · `POST evaluation-criteria` · `PATCH evaluation-criteria/{id}` | List: anyone. Write: `performance.manage` (administration). | Changes apply from the next cycle (open cycles keep their snapshot). |
| Evaluations | `GET evaluations` (`scope=mine\|to_evaluate\|all`, filters cycle/department/employee/status/year/month) · `GET evaluations/{id}` · `PUT …/{id}/scores` · `POST …/{id}/submit` · `/exclude` `{reason}` · `/reopen` `{reason}` · `/reassign` `{evaluator_employee_id}` · `/acknowledge` · `/comment` `{comment, is_objection}` · `/hr-response` `{response}` | Fill/submit/exclude: the evaluator (Administration for top-level managers). Reopen/reassign: `performance.manage`. Acknowledge/comment: the employee. HR response: `evaluations.respond` (hr). | **Visibility:** the employee (only once submitted), their managers and Admin/HR; anything else is **404**. Never one's own form as evaluator/HR. Grades 1–5 with `grade_label`; `attendance` is live on drafts, frozen at submission. Comment/objection once, within 5 working days of (re)submission. Reopen only until acknowledged and never in a frozen year (422); on reopen the earlier comment/response move to `comment_history`. |
| Year summary | `GET employees/{id}/evaluations/summary?year=` | The employee, their managers, Admin/HR (others 404) | `data: null` until generated; averages per criterion + overall, word + number; frozen after December. |
| Consistency | `GET performance/consistency?year=&month=` | `performance.monitor` (administration, hr, auditor) | Completion per department and evaluator, grade distribution per evaluator (null under 3 graded forms), `uniform_months` (3+ identical forms). Never individual grades. |
| Cycles | `GET performance/cycles` · `GET performance/cycles/{id}` | `performance.monitor` | Per department: evaluations done/total, report status, complete, **Late** flag. |
| Department reports | `GET department-reports` · `GET department-reports/{id}` · `PATCH …/{id}` `{notes}` · `POST …/{id}/refresh` · `POST …/{id}/submit` | View: `department_reports.view_all` (administration, hr) or the department's managers (subtree). Edit/refresh/submit: the department's manager. | Sections are a compiled snapshot (attendance, leave, pending requests, evaluations x/y, custody, circular acknowledgments); refresh while draft; frozen at submit. |
| Web Push | `GET push/vapid-public-key` · `POST push-subscriptions` · `DELETE push-subscriptions` | Any logged-in user | Send `PushSubscription.toJSON()`; `enabled: false` (key null) when the server has no VAPID keys. Unsubscribe on logout. Every in-app notification is pushed; complaint, warning and evaluation notifications push only a generic text + link (nothing private on lock screens). |

## 2026-11-20: Complaints (new endpoints)

Complaints are the most sensitive area: **a complaint you may not see is always a 404** (never 403), lists and counts
only contain what you may see, and notifications are content-free.

| Area | Endpoints | Who | Notes |
|---|---|---|---|
| Filing | `GET complaints/accused-options?search=` · `POST complaints/level-preview` · `POST complaints` | Any employee, for themselves only (no anonymity, no on-behalf) | 1–5 accused (employees and/or departments). The preview returns the minimum level the accused force; filing raises the level automatically. |
| Handling | `GET complaints` · `GET complaints/{id}` · `POST …/{id}/raise` · `/forward` · `/take` · `/assign` · `/close` · `/disclose` | Shape depends on the caller: complainant, current handler, or a person the outcome was disclosed to | Levels: normal, confidential, very_confidential, owner. Raise only (never lower). `forward`: a manager hands a normal complaint to Admin & HR. `close` is final (with a note the complainant reads); `disclose` lets chosen accused people see status + closing note. The complainant sees a handler **role label**, never a name. |
| Messages & files | `GET/POST complaints/{id}/messages` · `GET/POST complaints/{id}/attachments` · `GET …/attachments/{id}/download` | Complainant: `shared` only. Handlers: `shared` or `internal`. | Files PDF/JPG/PNG ≤ 10 MB, encrypted; download returns a 5-minute signed URL. Read-only after closing. |
| Oversight | `GET complaints/{id}/access-log` · `GET complaint-access-logs` | Current handlers (one complaint); the owner (all, metadata only) | Who / when / action, never content. |
| Delegations | `GET/POST complaint-delegations` · `POST complaint-delegations/{id}/revoke` | The CEO (channel `ceo`) / the owner (channel `owner`), personally | Delegate loses access at once on revoke; never sees complaints where they are a party. |
| Counters | `GET complaints/dashboard` · `GET complaints/stats/auditor` | Dashboard: anyone (own counts). Stats: auditor only. | Auditor: monthly counts only, values 1–2 shown as `"<3"`. |

## 2026-11-20: Store and custody (new endpoints)

Permissions: `store.manage_catalog` (storekeeper, administration), `store.receive_stock` / `store.handover`
(storekeeper), `store.adjust_stock` (administration), `store.view_all`, `custody.manage` (storekeeper),
`custody.write_off` (administration), `custody.view_all`, `inventory.manage` (administration). New role `storekeeper`.

| Area | Endpoints | Who | Notes |
|---|---|---|---|
| Catalog | `GET/POST store/categories` · `PATCH store/categories/{id}` · `GET/POST store/items` · `GET/PATCH store/items/{id}` · `GET store/items/{id}/units` · `GET store/items/{id}/movements` | List/show: anyone. Write: `store.manage_catalog`. Units/movements: `store.view_all`. | Employees see `availability` (available / out_of_stock) only; quantities for `store.view_all`. Never deleted (deactivate). Unit/kind/serial tracking locked after the first movement. |
| Stock | `POST store/receipts` · `POST store/adjustments` · `POST store/write-offs` | `store.receive_stock` · `store.adjust_stock` · `custody.write_off` | Append-only ledger; stock never below zero (422). Reason required for adjustments and write-offs. |
| Item requests | `GET/POST item-requests` (`ready=1` for the storekeeper) · `GET item-requests/{id}` · `POST …/{id}/withdraw` · `PATCH …/{id}/lines` · `POST …/{id}/close` · `POST …/{id}/handovers` | Request: oneself, a manager on behalf, or (shared, `for_department_id`) the department's manager / follow-up person. Lower lines: the final (Administration) approver. Close: `store.adjust_stock`. Handover: `store.handover`. | Chain manager → administration via `approval-steps`. Quantities can only be lowered. Partial handovers allowed; stock is deducted at handover only. |
| Handovers | `GET/POST handovers` · `GET handovers/{id}` · `POST …/{id}/acknowledge` · `POST …/{id}/attachments` · `GET …/{id}/print` | Direct handover / scan upload: `store.handover`. Acknowledge: the receiving employee. | `HO-` numbered. Until acknowledged the custody is not the recipient's personal responsibility. `print` = Arabic HTML to print and sign. |
| Custody | `GET employees/{id}/custody` · `GET departments/{id}/custody` · `POST custody/{id}/return` · `POST custody-returns/{id}/decision` · `POST custody/{id}/write-off` · `POST custody/{id}/transfer` · `PUT departments/{id}/custody-follower` · `GET employees/{id}/termination-checks` | Return/transfer: `custody.manage`. Damaged-return decision / write-off: `custody.write_off`. Follower: the department manager or `inventory.manage`. Termination check: hr or `custody.view_all`. | Damaged returns don't go back to stock until Administration decides (repaired / written_off). Transfers create a new handover the new holder acknowledges. Termination with open custody is a warning, not a block. |
| Inventory counts | `GET/POST inventory-schedules` · `PATCH inventory-schedules/{id}` · `GET inventory-counts` · `GET inventory-counts/{id}` · `PUT …/{id}/lines` · `POST …/{id}/submit` · `POST …/{id}/review` | Schedules/review: `inventory.manage`. Fill/submit: the department's follow-up person or manager. | Counts open from the schedule; 3 working days to submit (reminders; overdue → Administration). |
| Requests | `POST fault-reports` now accepts `custody_record_id` (own or department shared custody) | | |

**Deep links:** `/store/requests/{id}`, `/store/handovers/{id}`, `/store/items/{id}`, `/custody/counts/{id}`,
`/custody/employees/{id}`, `/custody/departments/{id}`.

## 2026-11-19: Workflow, leave and requests (new endpoints)

All under `/api/v1`, Bearer token. Full request/response shapes in `docs/openapi.json`.

| Area | Endpoints |
|---|---|
| Approvals | `GET approvals/inbox` · `POST approval-steps/{id}/approve` `{note?}` · `POST approval-steps/{id}/reject` `{reason}` · `GET/PATCH approval-chains[/{id}]` · `PUT approval-chains/{id}/steps` · `GET/POST delegations` · `POST delegations/{id}/revoke` |
| Leave types and balances | `GET/POST/PATCH leave-types` · `GET/PUT leave-types/{id}/entitlements` · `GET employees/{id}/leave-types/available` · `GET employees/{id}/leave-balances[/history]` · `POST employees/{id}/leave-balances/opening` and `/adjustments` · `GET/POST employees/{id}/leave-entitlements` · `GET leave-balances` (team) |
| Leave requests | `POST leave-requests/quote` · `GET/POST leave-requests` · `GET leave-requests/{id}` · `POST leave-requests/{id}/withdraw` · `/cancel` · `/shorten` · `/attachments` · `GET leave-calendar` |
| Requests | `GET/POST administrative-needs` · `GET administrative-needs/{id}` · `POST administrative-needs/{id}/withdraw` · `GET/POST fault-reports` · `GET fault-reports/{id}` · `POST fault-reports/{id}/status` · `GET attachments/{id}/download` |
| Notifications | `GET notifications` · `GET notifications/unread-count` · `POST notifications/{id}/read` · `POST notifications/read-all` |
| Profile | `PATCH auth/me/locale` `{locale: ar|en}`; `auth/me` and login `user` now include `locale` |

**Notification deep links** (`url_path` in each notification): `/requests/leave_request/{id}`,
`/requests/administrative_need/{id}`, `/fault-reports/{id}`. `subject_type` uses the same names.

**File downloads** (attachments, documents, contract files, photos) all return `{"data": {"url", "expires_at"}}` with a
5-minute signed URL. Restricted (medical) attachments appear to managers as `{id, restricted: true}` only.

## 2026-11-19: Authentication (breaking)

All calls that rely on the refresh cookie must send credentials (`fetch(..., { credentials: 'include' })`,
axios `withCredentials: true`). JavaScript never sees the refresh token. Frontend and API must be on the **same site**
(e.g. `hr.company.com` + `api.company.com`, or `localhost:5173` + `localhost:8000` in development).

| Endpoint | Contract |
|---|---|
| `POST auth/login` `{login, password}` | `200 {data: {token, token_type: "Bearer", expires_in: 900, user}}` + cookie `hr_refresh_token` (`HttpOnly; Secure; SameSite=Strict; Path=/api/v1/auth; Max-Age=30 days`). `422` generic failure, `429` throttled. |
| `POST auth/refresh` (no body, no Bearer) | `200` same body as login + a **new** cookie (the old one is dead). `401` (cookie cleared) when the cookie is missing/unknown/revoked, unused for 30 days, or the account is disabled → go to login. Re-sending an already-used cookie ends that login (theft detection), **except** within 30 s of a refresh (second tab): then just `401` without logout, retry with the current cookie. Keep one refresh in flight. `429` after 30/min. |
| Access token | Valid for `expires_in` seconds (900); at expiry every call returns `401`. Refresh shortly before, or once on a `401`, then retry. |
| `POST auth/logout` | Bearer **optional**, always send credentials. Works with the Bearer, the cookie alone, or both. `200` + cookie cleared; `401` (cookie cleared) when neither is valid (treat as logged out). `429` after 30/min. |
| `POST auth/logout-all` | Bearer. Ends every session of the user, clears the cookie. |
| `POST auth/change-password` | Bearer, `{current_password, password, password_confirmation}`. `200` **login-shaped body + a new cookie**: switch to the NEW token; the old token and cookie stop working; all other devices are logged out. |
| Temporary password users | Can log in and refresh; until they change the password only `auth/me`, `change-password`, `logout`, `logout-all`, `refresh` work (others: `403 password_change_required`). |

## 2026-11-19: Work schedules (breaking)

- `GET schedules`, `GET schedules/{id}`: `days` is **removed**. New: `current_version: {id, effective_from, days[]} | null`
  and `versions[]` (oldest first, each with `days`).
- `PATCH schedules/{id}` with `days` **requires** `effective_from` (today or later once the schedule is used); the same
  date replaces that version.
- `GET employees/{id}/schedule`: adds `version: {id, effective_from, days}` in effect on the requested date.
- `PATCH settings` (`weekend_days`): `422` listing the schedules that still have hours on a newly added weekend day.
- Yearly-repeating holidays are limited to 31 days (`422`).

## 2026-11-19: Documentation

- OpenAPI document: `docs/openapi.json` (browsable under `/docs`, not in production).
