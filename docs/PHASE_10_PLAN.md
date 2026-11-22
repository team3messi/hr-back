# Phase 10 Plan: Frontend Essentials, Exports and the Low Security Items

**Status:** 🚧 **Approved 2026-11-22; started** (auditor's tests first). All Phase 10 questions are decided (Q1–Q6, 2026-11-22); the full list is in `PHASE_11_PLAN.md` §0.
**Scope (owner, 2026-11-21, priority group 1):** F2–F8 (the frontend integration requests), **Excel / PDF export and
ready-made reports**, and the remaining **Low** security items. F1 (dashboard) is planned in `PHASE_11_PLAN.md` §2
(owner's priority group 2; see conflict C3). The new business modules are in `PHASE_11_PLAN.md`.
**Process (unchanged from the security audit, CLAUDE.md A.15):** before each item is built, the independent auditor
reviews its permission matrix and writes the failing security tests (tagged `security-spec`); workers fix until they pass;
the auditor re-verifies and tries to bypass; the group must be empty (or justified) before the phase closes.

**Out of scope (owner):** payroll, salary certificates and other self-service letters, loans and advances, a separate
follow-up department, a mobile app, WhatsApp, SMS. **F9** (complaints at end of service) is dropped: complaints continue
normally with their handler. The fingerprint device connection stays deferred to go-live (`/iclock` off).

**Security model every item follows:** a Policy for every action; list queries scoped **before** filters; `abilities`
flags on every resource (F3); nobody acts on their own record; audit logging; complaint data never leaves the complaint
module.

---

## 1. Owner decisions (2026-11-21), unchanged

| # | Request | Decision |
|---|---|---|
| F1 | Dashboard aggregates | **Yes.** Planned in `PHASE_11_PLAN.md` §2 (with the owner's new "Dashboard" feature, which is the same thing). |
| F2 | Unified requests feed | **Yes**, reusing each model's `isVisibleTo` and the H-17 masking. |
| F3 | Ability flags | **Yes, strongly preferred.** Computed from the **same policies** the endpoints use. UX only; the backend still enforces everything. |
| F4 | Cross-employee attendance range | Extend the existing endpoints, same scope rules. |
| F5 | All-contracts list | HR only (`contracts.view_all`). |
| F6 | Salary | Stored **on the contract** (history kept); the employee resource shows the **current** salary, read-only, from the active contract. Readable by the **employee and HR only** (not managers, the CEO or the Deputy CEO); written by HR, **never their own**; hidden from the system admin in audit logs. |
| F7 | Cookies | Frontend and API on the **same site** in production (pre-launch checklist #13). Nothing to build. |
| F8 | Complaints removed from the employee record | Correct (privacy rule). Nothing to build. |
| — | No account-wide login lockout | Agreed (G-14): spraying is throttled per IP. |
| — | Notifications | Browser push and email only. **Document for hr-front:** on iPhone, Web Push works only when the site is added to the Home Screen (installable site: web app manifest + service worker, iOS 16.4+), and permission must be asked from a user tap. Backend: nothing to build (VAPID push exists). |

---

## 2. F3: `abilities` flags (foundation: build first)

1. **Data model:** none.
2. **Endpoints:** every main resource gains `abilities: {action: bool}` (requests, leave, approvals, complaints,
   evaluations, letters, warnings, renewals, store, custody, circulars, memos, issues, terminations, users, devices,
   quarantined punches, schedule overrides, password-reset requests, and every Phase 11 resource). Lists compute them per
   row without extra queries (eager loads).
3. **Permission matrix:** a flag is `true` exactly when the endpoint would answer 2xx for this viewer and this record now
   (role, scope, self rule, record status, seat rule). It is computed by calling the same policy / access-service method.
4. **Risks:** drift (a flag says yes, the endpoint refuses: UX bug; a flag says no, the endpoint accepts: the button is
   hidden but the hole is open); **disclosure through flags** (e.g. a `can_handle` flag on a complaint revealing the
   channel or level; a flag on another employee's record revealing that a warning exists). Complaint resources expose only
   flags the viewer could learn anyway; records the viewer may not see are never returned, so no flag exists for them.
5. **Auditor tests first:** a permanent **flag = endpoint** contract test: for each resource and each account type (the
   role-probe pattern already used for `FRONTEND_HANDOFF.md`), build a record in each relevant state, read its
   `abilities`, call every action, and assert `flag ⇔ 2xx/422-business-rule`. Plus: no flag on complaint resources reveals
   level, channel or party status beyond what the viewer already sees.
6. **Notifications:** none.
7. **Open question:** none (decided).

**Frontend:** replace the "pending Phase 10" column of `FRONTEND_HANDOFF.md` with the flag names; show buttons from flags.

## 3. F6: Salary

1. **Data model:** `contracts.salary numeric(12,2) NULL`, in IQD (Q3: one currency, no currency column);
   `Employee::FINANCIAL_ATTRIBUTES` gains the derived `current_salary` (from the active contract). Audit redaction: salary
   fields are financial (values `[hidden]` except for HR, V11).
2. **Endpoints:** `POST/PATCH contracts` accept `salary` (HR); `GET employees/{id}` shows `current_salary` (employee, HR);
   `GET employees/{id}/contracts` and `GET contracts` show `salary` per contract to the same viewers only.
3. **Permission matrix:**

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| Read own `current_salary` / own contracts' salary | own | own | own | own | own | — | own | F6 |
| Read others' salary | — | — | all | — | — | — | — | F6 (`employees.view_financial`) |
| Write salary (contract create / edit) | — | — | all **except own** | an HR member's, only when no other HR member is active | same as CEO | — | — | F6 + H-04 (Q2 decided) |
| Audit values of salary changes | — | — | ✔ | — | — | `[hidden]` | — | V11 |

4. **Risks:** leakage through the contract list (managers can read their staff's contracts today), the audit log, exports,
   notifications (renewal), letter templates (a `{{salary}}` placeholder), sorting or filtering by salary (order reveals
   values), request history, OpenAPI examples. Self-raise by HR.
5. **Auditor tests first:** salary absent (not `null`: absent) for DH / CEO / Deputy / SA / SK on employee, contract and
   contract-list resources, exports and notifications; `sort`/`filter` on salary refused for non-HR; HR editing its own
   contract's salary → 403, another HR member → 200; system admin sees `[hidden]` in audit values; an employee sees only
   their own.
6. **Notifications:** none new. Existing renewal notifications never carry the salary.
7. **Open questions:** Q2, Q3 (below).

## 4. F2: Unified requests feed

1. **Data model:** none (a UNION query over the request types, like `employees/{id}/request-history`).
2. **Endpoints:** `GET requests/feed?scope=mine|team|awaiting_me&type=&status=&from=&to=` (cursor-paginated).
3. **Permission matrix:** `mine` = own requests (everyone with an employee record); `team` = requests of the viewer's
   managed subtree (DH) or all (`requests.view_all`, HR); `awaiting_me` = steps the viewer may decide now (incl.
   delegations). Each row passes the type's own `isVisibleTo`. System admin: empty (no employee record), never a 5xx.
4. **Risks:** a union that skips one type's visibility rule; restricted leave types leaking in the feed (`type: sick_leave`);
   counts in `meta` revealing hidden rows; filters applied before the scope.
5. **Auditor tests first:** per account type, feed ids == the union of the per-type lists the viewer may see; restricted
   types masked for managers and the CEO / Deputy; `awaiting_me` never contains the viewer's own request; filters can't
   widen the scope.
6. **Notifications:** none.

## 5. F4: Cross-employee attendance range · F5: All-contracts list

| | F4 | F5 |
|---|---|---|
| Endpoints | `GET attendance/department?department_id=&from=&to=&employee_id=` (extends today's single-`date` endpoint; max 93 days, paginated by employee) | `GET contracts?status=&ends_before=&employment_type=` |
| Matrix | DH: its subtree (never its own row in "team" views, as today); HR, CEO, Deputy: all (`attendance.view_all`) | HR only (`contracts.view_all`); salary per §3 |
| Risks | Range or department filter widening the scope; restricted leave visible through attendance status (`on_leave: sick`) | Managers reaching other departments' contracts |
| Auditor tests | Scope per role; leave status masked as "leave" for managers / CEO / Deputy | Non-HR 403; salary rules of §3 |

## 6. Excel / PDF export and ready-made reports (HIGH priority)

1. **Data model:** `exports` (id uuid, `user_id`, `list_key` (enum), `format` (xlsx | pdf), `filters` jsonb (validated,
   normalized), `status` (queued | running | done | failed | expired), `row_count`, `file_path`, `file_size`, `error_code`,
   `created_at`, `finished_at`, `expires_at`). Files on the private disk under `exports/{user}/{uuid}.{ext}`, deleted when
   expired (the row is kept). Every export is audit-logged: who, which list, filters, row count (never row values).
2. **Endpoints:**

| Method | Path | Purpose |
|---|---|---|
| GET | `exports/catalog` | List keys and reports this viewer may export (with allowed filters and formats) |
| POST | `exports` `{list, format, filters}` | 202 `{id, status: queued}`; validated with the **list's own request rules** |
| GET | `exports`, `exports/{id}` | My exports and their status (only mine) |
| GET | `exports/{id}/download-link` | 5-minute signed link (`by` = requester), like other files |
| GET | `exports/{id}/file` (signed) | Re-checks at download: requester active, still allowed to that list, export mine and not expired |

   **List keys (first cut):** employees, attendance (daily and monthly), leave requests, leave balances, contracts,
   requests (feed), item requests, custody (employee and department), evaluations year summaries, department reports,
   circulars acknowledgments, plus Phase 11 lists as they are built. **Ready-made reports:** monthly attendance summary per
   department, lateness and absence, leave balances, contracts ending in N days, custody per employee / department,
   headcount by department and employment type, requests by type and status, evaluation completion; and for the **Deputy
   CEO only**, the existing monthly complaint counts (numbers only, as on screen).
3. **Permission matrix:** an export is allowed exactly when the viewer may call the list, with the same filters.

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| Export a list | own rows | subtree rows | all rows | the rows they see | the rows they see | settings / audit lists only (see Q6) | store / custody rows | same scope + masking as the list |
| Export complaint data | — | — | — | — | counts only | — | — | owner rule |
| See / download an export | own | own | own | own | own | own | own | requester only, re-checked |

4. **Security risks:** a builder that reads models directly and bypasses the list's scope or masking; filters widening
   the scope (`employee_id` outside the subtree); **formula injection** (`=`, `+`, `-`, `@`, tab, carriage return at the
   start of a cell: values are written as strings and such values are prefixed with `'`); a leaked or forwarded link;
   permissions removed between request and download; data in queue payloads or `failed_jobs`; huge exports (memory, disk,
   denial of service); file metadata (author name) and file names built from user input; PDF injection (every value
   escaped, no remote resources, as in `MpdfLetterRenderer`).
   **Design rule:** each export calls the **same list Action** (scope + filters) and the **same API Resource** (masking),
   then flattens the resource output to columns. Nothing reads the model directly.
5. **Auditor tests first:**
   - For every list key × account type: exported row ids and cell values == what the list API returns (restricted leave as
     "Leave"; no financial or salary columns for non-HR; salary only for HR and for the employee's own row).
   - A filter outside the scope (`employee_id` of another department) → empty or 403, never extra rows.
   - Complaint lists → 422 / 403 for every role; the Deputy's counts → only the Deputy, numbers only.
   - Formula injection: an employee name / leave reason / note equal to `=HYPERLINK(...)`, `+1`, `-1+1`, `@SUM(A1)`,
     `\t=1`, `\r=1` comes out as literal text.
   - Download: another user with the link → 403; after expiry → 410; the requester lost the permission or was deactivated
     → 403; a tampered signature → 403.
   - The queued job payload and `failed_jobs` hold only the export id; the audit row holds who / list / filters / count,
     no values.
   - Rate limit and row cap; the system admin without an employee record gets 403 on employee lists, never a 5xx.
6. **Notifications:** "Your export is ready" / "Your export failed": in-app and push to the **requester only**, no data and
   no link in the payload (the app opens the exports page). Not emailed (no download links in mailboxes).
7. **Open questions:** Q1, Q4, Q5, Q6 (below).

**Frontend:** an "Export" button on each list (shown when `exports/catalog` lists it), an "Exports" page polling
`exports/{id}` until `done`, then `download-link` → `file`.


## 6b. API contract details (fixed before the auditor writes the tests)

**`abilities` naming (F3).** Each record resource carries `abilities: {key: bool}`. The key is derived from the route:
the last path segment of an action route on that record (`POST leave-requests/{id}/withdraw` → `withdraw`,
`POST warnings/{id}/decide` → `decide`, `POST users/{id}/temporary-password` → `temporary_password`, hyphens become
underscores); `PATCH`/`PUT` on the record itself → `update`; `DELETE` → `delete`; `GET` of a sub-resource the record
owns (e.g. `GET complaints/{id}/access-log`) → `view_access_log`. A key is present on every row of that resource type,
for every viewer (`false` when not allowed). **Contract:** `abilities.k === true` ⇔ calling the matching route **now, with a valid body**, succeeds (2xx); `false` ⇔ it answers 403 or 404, or a 422 from the record's state (wrong status, own record, seat rule). A 422 caused only by an invalid body never makes a flag `false`.

**Salary (F6).** `contracts.salary` (string decimal, e.g. `"1500000.00"`, or `null`); `employees.current_salary`
(same format, from the active contract). For viewers who may not see them the keys are **absent**. Sorting or filtering
by `salary` for those viewers → 422.

**Feed (F2).** `GET requests/feed?scope=mine|team|awaiting_me&type=&status=&from=&to=` · cursor pagination
(`meta.next_cursor`). Rows: `{type, id, employee: {id, name}, status, submitted_at, leave_type?, abilities}`; a restricted
leave type for a viewer who may not see it is `{id: null, code: null, name: "Leave"}` (same as H-17).

**Attendance range (F4).** Extends the existing team endpoint (F4 decision): `GET attendance/department?department_id=&from=&to=&employee_id=` (today it takes one `date`; `date` stays accepted). Max 93 days → 422 beyond; rows per employee per day, paginated by employee. **All contracts (F5).** `GET contracts?status=&ends_before=&employment_type=`.

**Exports.** `POST exports {list, format: xlsx|pdf, filters: {...}}` → **202** `{data: {id, status: "queued"}}`;
unknown or forbidden `list` → **422** (`list`) for an unknown key and **403** for a known list the viewer may not open;
`filters` validated with the list's own request rules (422). `GET exports/{id}` → `{id, list, format, status, row_count,
created_at, finished_at, expires_at}` (404 if not mine). `GET exports/{id}/download-link` → `{url, expires_at}` (5 min,
409 while not `done`). `GET exports/{id}/file` (signed): another user → 403, expired → 410, requester lost the list
permission or deactivated → 403, bad signature → 403. **List keys:** `employees`, `attendance_daily`,
`attendance_monthly`, `leave_requests`, `leave_balances`, `contracts`, `requests`, `item_requests`, `custody_employee`,
`custody_department`, `evaluation_summaries`, `department_reports`, `circular_acknowledgments`. **Report keys:**
`report_attendance_monthly`, `report_lateness`, `report_leave_balances`, `report_contracts_ending`, `report_custody`,
`report_headcount`, `report_requests`, `report_evaluation_completion`, `report_complaint_counts` (Deputy CEO only).
There is **no** complaint list key (`complaints` → 422 unknown). **Cells:** every text cell is written as a string; a
value starting with `=`, `+`, `-`, `@`, tab or carriage return is prefixed with `'`. Numbers and dates are typed cells.
Columns = the list resource's fields (flattened `a.b`), in the viewer's language; masked or absent fields are absent
columns. **Audit:** one `audit_logs` row per export, event `export.requested` (meta: list, format, filters, row_count),
and `export.downloaded` per download; no row values.



**Pinned after the auditor's matrix review (lead, 2026-11-22, `SECURITY_AUDIT.md` §9.1):**
- *M-2:* resource families without a show route (approval steps, termination requests, password-reset requests,
  quarantined punches, schedule overrides) carry `abilities` on their **list rows**.
- *M-3:* a flag never depends on the request body: it answers "may this viewer do this action on this record now"
  (role, scope, self rule, record state, seat rule). Body rules (e.g. a disclose target, a reassign target) are checked by
  the endpoint (422).
- *M-4:* an idempotent no-op that answers 200 (activate an active account, acknowledge again) has its flag `true`.
- *M-7:* salary sorting and filtering use `sort=salary` / `sort=-salary` and `salary_min` / `salary_max`; for viewers who
  may not see salaries any of them → 422.
- *M-10:* feed row `type` values: `leave_request`, `administrative_need`, `fingerprint_correction`, `item_request`,
  `memo`, `fault_report` (the request-history names).
- *M-11:* `attendance/department` for a viewer who is neither a manager of that department nor `attendance.view_all` →
  403 (as today).
- *M-12:* the export **job re-checks** the requester's permission and scope when it runs (not only at download); a
  requester who lost it → the export fails (`error_code: forbidden`), no file.
- *M-13:* export filters stored in the audit meta follow V11 (values `[hidden]` for the system admin).
- *M-14:* "another user with the link" = a signed link whose `by` names a different user than the one opening it
  (signed links open without a token).
- *M-15:* each list key maps to one existing list endpoint and its request rules: `employees` → `GET employees`,
  `attendance_daily` → `GET attendance/department`, `attendance_monthly` → `GET attendance/monthly`, `leave_requests` →
  `GET leave-requests`, `leave_balances` → `GET leave-balances` (the team balances list), `contracts` → `GET contracts`, `requests` →
  `GET requests/feed`, `item_requests` → `GET item-requests`, `custody_employee` → `GET employees/{id}/custody`
  (`filters.employee_id` required), `custody_department` → `GET departments/{id}/custody` (`filters.department_id`
  required), `evaluation_summaries` → `GET employees/{id}/evaluations/summary` rows for the viewer's scope,
  `department_reports` → `GET department-reports`, `circular_acknowledgments` → `GET circulars/{id}/recipients`
  (`filters.circular_id` required). xlsx: one sheet, a header row of the column keys' labels, then one row per item;
  pdf: the same table, RTL in Arabic.
- *Q5d:* a 3rd export while 2 of the user's are running **waits queued** (no 429); the 6th request within 10 minutes → 429.


**Owner decisions on the auditor's review (2026-11-22, `SECURITY_AUDIT.md` §9.1 / §9.3):**

| Point | Decision |
|---|---|
| M-1 flags | A flag depends **only on data the viewer can already see**. When the endpoint then refuses because of a hidden record (a pending termination, an open warning), a viewer who may not know about it gets a **generic 422** message with no mention of the hidden record. The auditor tests both the flag and the message. |
| M-6 salary for deciders | **Narrow exception to F6:** the decider of an **open** renewal or termination case sees **that one employee's current salary on the case only, while the case awaits their decision**. Never in lists, exports or other screens; **every view is audited**; HR must not put salary figures in free-text notes (the recommendation / note fields reject them: see the auditor's spec). Auditor's tests first. |
| M-6 notes | The 7-format check stays as a safety net and "no salary figures in notes" goes into the HR guidance. **Plus:** the renewal recommendation gets a structured **`proposed_salary`** field (IQD), protected like salary: visible to HR and the case's decider only (while it awaits their decision), absent from lists and exports, `[hidden]` in audit values for the system admin. Auditor's tests first. |
| M-9 feed | The CEO and the Deputy see in the feed only their own requests and what awaits their decision; company-wide fingerprint corrections are **not** in their `team` scope. |
| G-19 delegations | CEO complaint delegations (grant / revoke) are logged in the **complaint access log**, never in `audit_logs`. The `complaint_delegations` table becomes **append-only** at the database level (no UPDATE, no DELETE; a revocation is a new row), and the delegation reason is **encrypted** like other complaint text. |
| H-33 edge | An override starting today when **no target's workday has started** (all off) applies at once, like a future override. |
| G-26 edge | When excluding the submitter leaves nobody at a step, the step **escalates up** (the next level up the tree; at the top HR; if HR is the submitter, another HR member, else the CEO / Deputy); never back to the submitter. |
| M-1 leak (party approver) | **Invisibility instead of a refusal:** a password-reset request is invisible to a seat holder who is a party to an open complaint of that employee (no list row, no notification, approve / reject 404); the other seat holder decides. **General rule:** wherever a refusal would reveal a hidden record, the record is invisible (404) to that viewer; the generic 422 stays only where invisibility isn't possible. If both seat holders are parties, or the other seat is vacant, the request stays pending and HR sees only "waiting for approval", with no reason (supersedes H-01 decision 2). |
| CEO / Deputy account view | Each gets a **read-only** view (`GET users/{id}`) of exactly the accounts it may act on under V6 / V7: login, roles, active flag, last login, nothing else; every other account 404. |
| CEO / Deputy approval lists | The CEO and the Deputy see the **pending** attendance devices and **pending** past schedule overrides that they may approve (not their own), read-only except Approve. Auditor's tests first. |
| Account view, everyone (lead, follows the 404 rule) | `GET users/{id}` answers **404** (not 403) to anyone not allowed to view that account. **Breaking for hr-front.** |
| Whole-company complaints vs G-38 | The **earlier decision wins:** the root department is exempt from G-38; a complaint against the whole company stays normal and waits in HR. G-38 applies to every other department whose subtree contains HR. |
| Deleting overrides | Deleting a schedule override that covers a past date, or today after any target's workday started, needs a **second person** (202 pending), like creating one; deleting a future-only override stays immediate. |
| M-9 heads | A CEO / Deputy who heads a department gets that subtree in the `team` feed like any head; only the company-wide (view_all) part is removed. |
| Lead (round 2) | F4 range: a head's own row is included, as in today's single-date view. L-A3: every signed file route re-checks that the requester's account is usable and refuses a link issued before their last password change. P-A02: termination-cancelled leave and holiday refunds are audited. M-1: reset-request notices to seat holders carry no request id. G-24: emails are unique ignoring case. G-26: a step whose only possible approver is the submitter stays pending (accepted residual, as V20 vacancies). |
| G-38 roots | The whole-company exemption applies **only when there is exactly one top-level department**; with several roots, a root containing HR is treated like any department containing HR (very confidential). |
| Lead (round 3) | Revocation rows of complaint delegations are checked by the database (copy of the grant, by its delegator). Exports stuck `running` over 30 min fail with `timeout`. `report_contracts_ending` has exactly the approved columns. `report_requests` follows the feed's team scope (M-9). |
| Editing applied overrides (lead, follows H-31 / H-32 and the delete rule) | An edit of an **applied** override that needs a second person never changes what applies until it is approved: the proposal is stored apart (`pending_changes`), the applied version keeps applying, approval copies it in; a never-applied pending override is still edited directly. |
| Reject / withdraw pending overrides | For a pending create, a pending edit and a pending deletion: an approver (never the requester) may **reject** with a note, and the requester may **withdraw**; only the pending part is discarded (the applied version stays); audited. `POST schedule-overrides/{id}/reject`, `POST schedule-overrides/{id}/withdraw`. |
| G-35 | A session ends **90 days** after the password login that started it (`HR_REFRESH_ABSOLUTE_DAYS`), however often it is used; the 30-day inactivity rule stays. |
| Exports (lead + auditor) | An export refuses (422) any filter its list doesn't have; the attendance and lateness reports show employee number and name, resolved through `GET employees` as the requester. |
| Accepted risks | **G-28, G-29, P-B16, P-B04, P-B06, G-30, P-A03** (P-A03 verified at the proxy as part of pre-launch checklist §7 #4). |
| Fixed instead | **New hire straight into one's own department:** same rule as H-26 (creating is like moving): another HR member, or the CEO / Deputy, does it. **G-36:** a PDF requirement ("record … the request number"): item requests get a human-readable number **`IR-YYYY-NNNN`** (sequential per year, like the other documents), shown in the API and on the handover print. |


## 6d. Ready-made reports: definitions (owner APPROVED all 8, 2026-11-22)

A report is **an existing list run as the requester** (same scope, masking and filters as the screen), optionally
**grouped** into counts. Who may run it = who may call its source. Nothing reads models directly.

| Key | Source (as the requester) | Filters | Rows / columns | Who (follows the source) |
|---|---|---|---|---|
| `report_attendance_monthly` | `GET attendance/monthly` | `department_id`, `year`, `month` | per employee: present, incomplete, unexcused / excused absent, on leave (no type), worked, late, early leave, overtime (minutes / days) + the department total row | DH (subtree), `attendance.view_all` (HR, CEO, Deputy) |
| `report_lateness` | `GET attendance/monthly` | same | only employees with lateness > 0: late days / minutes, early-leave days / minutes, total lateness; sorted by total lateness, highest first | same |
| `report_leave_balances` | `GET leave-balances` | `department_id`, `at` | per employee × leave type: entitled, used, remaining (restricted types masked for managers, as the list) | DH (subtree), `leave.view_all` (HR) |
| `report_contracts_ending` | `GET contracts` (F5) | `days` (default 30, max 365) → `ends_before` | employee, department, employment type, contract end, renewal case status; **no salary column** | HR (`contracts.view_all`) |
| `report_custody` | `GET custody` | `department_id`, `employee_id`, open only | holder (employee or department), item, quantity, since, condition | `custody.view_all` (HR, storekeeper) |
| `report_headcount` | `GET employees` (active) | `department_id` | **counts** by department × employment type, with totals | `employees.view_all` (HR, CEO, Deputy); DH its subtree |
| `report_requests` | `GET requests/feed` (F2, `scope=team`) | `from`, `to`, `type` | **counts** by request type × status | DH (subtree), HR (all); the CEO / Deputy get only their own (M-9) |
| `report_evaluation_completion` | `GET performance/consistency` | `year`, `month` | per evaluator: forms, done, completion rate, uniform-grades flag (no grades, H-07) | `performance.monitor` (the Deputy CEO, H-10) |
| `report_complaint_counts` | `GET complaints/stats/monthly` | `year` | the Deputy's monthly counts, numbers only | the Deputy CEO only |

## 6c. Frontend alignment gaps (from hr-front's audit, `hr-front/docs/BACKEND_ALIGNMENT.md`, 2026-11-22)

The frontend developer is rebuilding hr-front on the real API and generates its client from `docs/openapi.json`. Their
later requests arrive in `hr-front/docs/BACKEND_REQUESTS.md` and are planned when they arrive.

| # | Gap | Today (checked in the code) | Work | Size |
|---|---|---|---|---|
| A1 | **Fully typed OpenAPI schemas** for every Resource | `EmployeeResource` is untyped (`additionalProperties: {}`: its `toArray` returns the financial-filter result, which Scramble can't read); `ComplaintResource` and `WarningResource` are `anyOf` unions of several "views" with **no discriminator**; 3 responses are untyped (`employees/{id}/evaluations/summary`, `letters/{type}/{id}/pdf`, `complaint-attachments/{id}/file`); line / history shapes inherit from these. | Typed `@return array{...}` shapes or explicit Scramble schemas for every Resource; a **discriminator** field (`view`, already present) on the multi-view resources; typed list/line/history items. Plus a permanent **OpenAPI lint test**: every Resource schema has typed properties (no `additionalProperties: {}`, no untyped arrays), every union has a discriminator. The salary and financial fields are documented as **optional** (absent for most viewers). | M |
| A2 | `PUT inventory-counts/{id}/lines` request body undocumented | It reuses the generic `CountActionRequest` and reads `lines.*.{id, counted_quantity, condition, note}` without validation rules, so OpenAPI shows no body. | A dedicated request with validation rules (`lines` required array; `id` uuid of a line of **this** count; `counted_quantity` decimal ≥ 0; `condition` enum; `note` ≤ 2000) → typed body in OpenAPI. Security: a line id from another count → 422 (auditor spec). | S |
| A3 | `handovers/{id}/print` through a signed link | Bearer-authenticated HTML (`Gate::authorize('view')`, `nosniff`): a new browser tab has no token, so it can't be opened. | `GET handovers/{id}/print-link` → `{url, expires_at}` (5 min, `by` = requester, like the other files); the signed route re-checks at open that the requester is active and may still view the handover; `Cache-Control: no-store`. The Bearer route stays for the API. **Auditor spec first** (bound, expired, permission lost, another user). | S |
| A4 | `GET item-requests` 500 for accounts without an employee record | **Fixed and pushed** (`554b4c7`, 2026-11-22), with a sweep test: every list route, every account type, no 5xx. | — | — |
| A5 | "Disputed absence" | No new flow (owner): a fingerprint correction with a reason, or a `problem` memo. | Documented in `FRONTEND_GUIDE.md` §3.8. | — |

## 7. Remaining Low security items

The auditor writes a `security-spec` test for each open Low item before it is fixed (or proposes an "accepted risk" line
with its reason; the owner decides): **G-19, G-21, G-23, G-24, G-26–G-32, G-35, G-36, G-38, P-B02, P-B04, P-B06, P-B14,
P-B16, P-A02–P-A06, P-C01**, plus **H-33** (today's overrides, decided) and the Info residuals of `SECURITY_AUDIT.md`
§8.3 #7. G-34 and P-A08 / P-A09 stay in the pre-launch checklist. Size: M (mostly small fixes).

---

## 8. Conflicts with existing decisions (not chosen silently)

| # | Conflict | Recommendation |
|---|---|---|
| C3 | **DECIDED (2026-11-22): as recommended.** The owner lists the **Dashboard** in priority group 2, while F1 (dashboard aggregates) is in the group-1 list "F1–F8". They are the same feature. | Build it once, in group 2 (`PHASE_11_PLAN.md` §2), so its counters can include clearance and onboarding; group 1 delivers everything else of F1–F8. |
| C5 | **DECIDED (2026-11-22): as recommended.** "Salary only for HR" in exports vs F6 "visible to the employee and HR". | Follow F6 everywhere: the employee's **own** rows include their own salary (e.g. their own contracts export); everyone else's only for HR. |

## 9. Open questions (each with a recommendation)

| # | Question | Recommendation |
|---|---|---|
| Q1 | The Excel library is a **new Composer package** (CLAUDE.md A.5 needs your approval). | **DECIDED (2026-11-22): OpenSpout** (latest stable), `composer audit` after adding it. PDF keeps using mPDF. |
| Q2 | HR's own salary: "never their own" (another HR member). If there is no other HR member? | **DECIDED (2026-11-22):** as H-04, the CEO or the Deputy CEO may edit it (they still can't read other salaries). |
| Q3 | Currency. | **DECIDED:** IQD only, `numeric(12,2)`, no currency column. |
| Q4 | Small exports: synchronous or always queued? | **DECIDED:** always queued. |
| Q5 | Export file lifetime and limits. | **DECIDED:** files kept 24 hours, then deleted; max 50,000 rows per export; 5 exports per user per 10 minutes, 2 running at a time. |
| Q6 | May the audit log be exported (HR, and the system admin with values hidden)? | **DECIDED:** not in the first cut. |

## 10. Build order and sizes (group 1)

| Step | Item | Size | Depends on |
|---|---|---|---|
| 1 | Auditor: matrices + `security-spec` tests for steps 2–6 | M | plan approval |
| 2 | F3 abilities flags (all existing resources) + the flag = endpoint contract test | L | — |
| 3 | F6 salary | M | Q2, Q3 |
| 4 | **Exports framework** + the first list keys (employees, attendance, leave, contracts, requests, custody, evaluations) | L | Q1, Q4–Q6 |
| 5 | Ready-made reports + the Deputy's counts export | M | step 4 |
| 6 | F2 feed, F4 attendance range, F5 all-contracts list | M | step 2 |
| 7 | Low security items (auditor specs first) | M | — (parallel) |
| 7b | Frontend alignment A1–A3 (A1 lint test first; A2, A3 after the auditor's specs) | M | — (parallel) |
| 8 | Docs: API changelog, `FRONTEND_HANDOFF.md` (flag names), FRONTEND_GUIDE (exports, iPhone push note), OpenAPI | S | all |

Sizes: **S** ≈ under a day, **M** ≈ 2–3 worker-days, **L** ≈ 4–6 worker-days; workers run in parallel on separate modules.

## 11. What the frontend gets

| Item | Endpoints | `abilities` |
|---|---|---|
| F3 | every resource | `abilities` object on each record (names listed in `FRONTEND_HANDOFF.md`) |
| F6 | `employees/{id}` (`current_salary`), contracts (`salary`) | `contract.abilities.edit_salary` |
| F2 | `requests/feed` | per row: `decide`, `withdraw`, `cancel` |
| F4 / F5 | `attendance/department` (range), `contracts` | — |
| Exports | `exports/catalog`, `exports`, `exports/{id}`, `download-link`, `file` | `catalog` drives the buttons |
