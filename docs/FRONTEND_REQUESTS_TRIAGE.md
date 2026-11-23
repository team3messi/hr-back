# Frontend backend requests: triage (2026-11-22)

**Source:** hr-front's `docs/BACKEND_REQUESTS.md` (not on git yet; the owner copied the list). It was written **before**
Phase 10 was pushed, so many rows are already solved. Every answer below was checked against the code and the
regenerated `docs/openapi.json` (typed, one tag per module).

**Built 2026-11-23** (every 🔨 row, auditor's tests first; full gate green). **Status:** ✅ **solved** (by Phase 10 or already there) · 🔨 **to build** (the auditor writes the tests first for anything
security-relevant) · ⛔ **refused** · ℹ️ **info** (nothing to do now).

## Batch 1: auth, complaint access log

| # | Request | Status | Answer for the frontend |
|---|---|---|---|
| B1-1 | `POST auth/ack-security-notice` | ⛔ refused (owner) | Someone who took over the account could dismiss it before the owner sees it; the notice clears only on a password change. |
| B1-2 | `confirm-email`: return the masked address + a machine code | ✅ done | Done: `{data: {code: "email_confirmed", email_masked: "n***@domain"}, message}`. |
| B1-3 | `complaint-access-logs`: `from`, `to`, `action` filters | ✅ done | Done: `from`, `to` (inclusive) and `action` (the action as you see it) narrow the list; no filter by person (V23). |
| B1-4 | `complaint-access-logs`: per-reference summary | ✅ done | Done: `GET complaint-access-logs/summary` (Deputy only): rows `{complaint_ref, entry_count, last_access_at}`, page-paginated. |
| B1-5 | Confirm-email link format | ✅ solved | `{FRONTEND_URL}/auth/confirm-email?token=…` (`HR_CONFIRM_EMAIL_PATH`). |

## Batch 2: organization, terminations, delegations, decisions

| # | Request | Status | Answer |
|---|---|---|---|
| B2-1 | Type `EmployeeResource` | ✅ solved (A1) | Fully typed; the name fields are `name` (request language), `full_name_ar`, `full_name_en`. |
| B2-2 | `GET employees/options?search=` | ✅ done | Done: `GET employees/options?search=&team=1`: `{id, employee_number, name}` of active employees; HR, CEO, Deputy and department heads; `team=1` = your departments; 60 requests / minute. |
| B2-3 | `GET delegations`: paging and 403 / empty behaviour | ✅ solved (doc) | Paginated (`per_page`); `delegations.manage` sees all, a manager sees the delegations they gave or received; others get an empty list. Documented in the guide. |
| B2-4 | `GET termination-requests/{id}` | ✅ done | Done: `GET termination-requests/{id}`: the same row as the list (incl. `abilities`), 404 otherwise. |
| B2-5 | `reject` body | ✅ done | Done: `{note}` required (max 2000), documented. |
| B2-6 | `requested_by.id`: user or employee? | ✅ solved (doc) | The **user** id (the HR member's account) + `name`. |
| B2-7 | Type the `terminate` 200 body | ✅ solved (A1) | `EmployeeResource`; protected accounts answer **202** with the termination request. |
| B2-8 | `approvals/decisions` enums | ✅ solved (A1) | `request_type` = `RequestType` enum, `decision` = `approved` \| `rejected`. |
| B2-9 | `departments/tree`: manager | ✅ solved | Each node has `manager: {id, name} \| null` (`id` = the manager's employee id). |

## Batch 3: approval chains, leave admin, administrative needs

| # | Request | Status | Answer |
|---|---|---|---|
| B3-1 | Chain / instance `steps`, `timeline` typed | ✅ solved (A1) | Typed objects (the lint test fails on untyped arrays). |
| B3-2 | One masking shape for restricted leave types | ✅ done | Done: everywhere (leave lists and detail, feed, calendar, request history): `leave_type: {id, code, name, unit}`, masked `{id: null, code: null, name: "Leave", unit}`; never `null` on leave rows. |
| B3-3 | Type `leave-balances` items + masked variant | ✅ solved (A1) | `balances: list<BalanceResource>`; the masked variant follows B3-2. |
| B3-4 | Picker for on-behalf administrative needs | ✅ done | Done: use `GET employees/options` (B2-2), `team=1` for your own team. |
| B3-5 | `administrative-needs`: `search`, `from`, `to` | ✅ done | Done: `search` (title, description, requester name / number), `from`, `to` (submission day). |
| B3-6 | Leave-type form lookups | ✅ solved | `GET document-types` for `attachment_document_type_id`; `gender` is the typed enum in `SaveLeaveTypeRequest`. |
| B3-7 | `leave-balances/history` | ℹ️ info | Typed (A1); the real body is Laravel's flat page. |

## Batch 4: devices, quarantine, letters, renewals

| # | Request | Status | Answer |
|---|---|---|---|
| B4-1 | Release / void body; void reason | ✅ done | Own request bodies; **void requires a `reason`** (audited); release also takes a `reason` (as before). |
| B4-2 | Type `meta.offline_period` | ✅ solved (A1) | Typed and always present (`null` without `device_id`). |
| B4-3 | Employee and device names on quarantined rows | ✅ done | Done: quarantined rows carry `employee: {id, name}` and `device: {id, name}` (null when unmatched). |
| B4-4 | `PATCH thank-you-letters/{id}` body | ✅ done | Done: documented body. |
| B4-5 | Open a renewal's `letter_document_id` | ✅ solved (doc) | `GET documents/{id}/download` → signed `url` (same rules as other documents). |
| RN-1 | `GET contract-renewals/{id}`: HR also gets `current_salary` (owner, added 2026-11-23) | ✅ done | Done: HR (with financial view) sees `current_salary` on the case detail exactly where it sees `proposed_salary`; never on its own case; every view audited. |

## Wiring pass

| # | Request | Status | Answer |
|---|---|---|---|
| W-1 | `EmployeeResource` typed; manager, schedule, salary | ✅ solved (A1, F6) | Typed; `current_salary` optional (employee + HR); manager = the department tree's `manager`; schedule = `GET employees/{id}/schedule`. |
| W-2 | One call for the record tabs | ✅ done | Done: `GET employees/{id}/overview`: parts `profile`, `contracts`, `documents`, `leave_balances`, `custody`, `schedule`, `job_history`, `evaluations`, `warnings`, `thank_you_letters`, `request_history` (first page); a part you may not see is absent; never complaints. |
| W-3 | Own photo | ✅ done | Done: `POST me/photo` (a real image; your own record only; audited). |
| W-4 | Own contact edit | ✅ done | Done: `PATCH me/profile` `{phone, address}` (other keys ignored; email only through the confirm-email flow; audited). |
| W-5 | Cross-employee attendance range | ✅ solved (F4) | `GET attendance/department?from=&to=`. |
| W-6 | Disputed absence / wrong time | ✅ solved (doc) | No new flow: a fingerprint correction with a reason, or a `problem` memo (FRONTEND_GUIDE §3.8). |
| W-7 | All contracts | ✅ solved (F5) | `GET contracts` (HR). |
| W-8 | Circular recipients: department name + counts | ✅ done | Done: rows carry `department: {id, name}`; `meta.acknowledged` and `meta.recipients` for the whole circular (`meta.total` stays the filtered count). |
| W-9 | Dashboard | ✅ done (Phase 11 group 2) | `GET dashboard`: per-viewer widgets; each count equals its linked list's `meta.total` (API_CHANGELOG, 2026-11-22 Phase 11 group 2). |
| W-10 | `POST employees` with the contract in the same call | ✅ done | Done: `POST employees` accepts an optional `contract` block (same rules and rights as `POST employees/{id}/contracts`, one transaction; errors under `contract.*`). |

## Memos, warnings, evaluations, department reports, complaints

| # | Request | Status | Answer |
|---|---|---|---|
| ME-1 | Type memo / issue history and approval | ✅ solved (A1) | Typed. |
| ME-2 | Author's department; managers list team problem memos | ✅ done | Done: `employee.department: {id, name}` on memo rows. |
| ME-3, ME-4 | Memo attachments, issues list | ℹ️ info | Exist; build the UI when ready. |
| WA-1 | Type respond / propose / decide / dismiss bodies | ✅ done | Done: documented bodies. |
| WA-2 | `employee_document_id`, attachments download | ✅ solved | Both on `WarningResource`; download through `documents/{id}/download` and `attachments/{id}/download`. |
| WA-3 | `GET warnings?employee_id=` | ✅ solved | The filter exists (scoped). |
| WA-4 | Who decides cases about the Deputy | ✅ solved (confirmed) | The CEO (V18); use `abilities.decide`, drop the role check. |
| EV-1, EV-3 | Type evaluation and consistency | ✅ solved (A1) | Typed, named `abilities` keys. |
| EV-2 | Scores / comment / reassign bodies | ✅ solved | Documented request bodies. |
| EV-4 | `performance.monitor` | ✅ solved (confirmed) | Deputy-only (H-10); HR doesn't have it. |
| EV-5 | Criteria management | ℹ️ info | Exists (`evaluation-criteria`). |
| DR-1, DR-2 | Report sections; PATCH body | ✅ solved (A1) | Typed sections; `UpdateReportRequest` documented. |
| DR-3 | Compare departments / cycles | ℹ️ info | Use `performance/cycles` + department reports. |
| CO-1 | Type complaint resources and pickers | ✅ solved (A1) | Named views, discriminator `viewer_role`; pickers and level preview typed. |
| CO-2, CO-4 | Not built in the UI yet | ℹ️ info | The endpoints exist. |
| CO-3 | Accused options and the CEO | ✅ solved (confirmed) | A complaint naming the CEO goes to the Deputy alone; naming both is refused (V2, V17). |



## Answers by hr-front's numbering (`hr-front/docs/BACKEND_REQUESTS.md`, 2026-11-23)

Status: **done** (built for this request) · **already solved** (it existed, or Phase 10 solved it) · **refused** · **later**
(after go-live). Every endpoint is in `docs/openapi.json` (typed; one tag per module).

| hr-front row | Status | Use | Explanation |
|---|---|---|---|
| Batch 1 #1 | refused | — | A person who took over an account could dismiss the notice before the owner sees it; it clears only on a password change (owner). |
| Batch 1 #2 | done | `POST auth/confirm-email` → `{data: {code: "email_confirmed", email_masked}, message}` | Machine code + the masked new address; show your own i18n text from `code`. |
| Batch 1 #3 | done | `GET complaint-access-logs?from=&to=&action=` | Inclusive dates on `occurred_at`; `action` is the action as you see it; no filter by person (V23). |
| Batch 1 #4 | done | `GET complaint-access-logs/summary` | Deputy only: `{complaint_ref, entry_count, last_access_at}` per opaque reference, page-paginated. |
| Batch 1 #5 | already solved | `{FRONTEND_URL}/auth/confirm-email?token=…` | The emailed link (`HR_CONFIRM_EMAIL_PATH`); the page calls `POST auth/confirm-email {token}`. |
| Batch 2 #1 | already solved | `EmployeeResource` in the OpenAPI | Fully typed: `name` (request language), `full_name_ar`, `full_name_en`; `current_salary` optional. |
| Batch 2 #2 | done | `GET employees/options?search=&team=1` | `{id, employee_number, name}` of active employees; HR, CEO, Deputy and department heads (a delegate can be anyone); 60 / minute. |
| Batch 2 #3 | already solved | `GET delegations?page=&per_page=` | Page-paginated; `delegations.manage` sees all, others the delegations they gave or received (empty list, never 403). |
| Batch 2 #4 | done | `GET termination-requests/{id}` | The same row as the list (incl. `abilities`); 404 if you can't see it. |
| Batch 2 #5 | done | `POST termination-requests/{id}/reject {note}` | `note` required (max 2000), now in the OpenAPI. |
| Batch 2 #6 | already solved | `requested_by.id` | It is the **user** id of the HR member who requested; compare it with `auth/me.id`, or just use `abilities.cancel`. |
| Batch 2 #7 | already solved | `POST employees/{id}/terminate` | 200 = `EmployeeResource` (typed); protected accounts answer 202 with the termination request. |
| Batch 2 #8 | already solved | `GET approvals/decisions` | `request_type` = the `RequestType` enum, `decision` = `approved` \| `rejected`. |
| Batch 2 #9 | already solved | `GET departments/tree` → `manager: {id, name}` | `manager.id` **is** the manager's employee id. |
| Batch 3 #1 | already solved | Chain / instance resources | `steps` and `timeline` items are typed objects. |
| Batch 3 #2 | done | every `leave_type` | One shape `{id, code, name, unit}`, masked `{id: null, code: null, name: "Leave", unit}`; `leave-calendar` returned `null` before. |
| Batch 3 #3 | already solved | `GET leave-balances` → `balances: list<BalanceResource>` | Typed; restricted types follow the one masked shape. |
| Batch 3 #4 | done | `GET employees/options` (Batch 2 #2) | Use `team=1` for the on-behalf picker. |
| Batch 3 #5 | done | `GET administrative-needs?search=&from=&to=` | `search` on title, description, requester name / number; dates on the submission day. |
| Batch 3 #6 | already solved | `GET document-types`; `gender` enum in `SaveLeaveTypeRequest` | Pick `attachment_document_type_id` from the document types; `gender` is a typed enum (null = everyone). |
| Batch 3 #7 | already solved | `GET employees/{id}/leave-balances/history` | Typed; the body is Laravel's flat page (`current_page`, `data`, `links`, …). |
| Batch 4 #1 | done | `POST …/release {reason}`, `POST …/void {reason}` | Own request bodies; a reason is **required for both** (audited). |
| Batch 4 #2 | already solved | `meta.offline_period` | Typed and always present (`null` without `device_id`). |
| Batch 4 #3 | done | quarantined rows → `employee: {id, name}`, `device: {id, name}` | `null` when the fingerprint matches nobody. |
| Batch 4 #4 | done | `PATCH thank-you-letters/{id}` | The body (`subject`, `body`, …) is now in the OpenAPI. |
| Batch 4 #5 | already solved | `GET documents/{letter_document_id}/download` → `url` | A 5-minute signed link, same rules as other documents. |
| Batch 4 #6 | done | `GET contract-renewals/{id}` → `current_salary` | HR with financial view sees it exactly where it sees `proposed_salary`; never on its own case; every view audited. |
| Wiring #1 | already solved | `EmployeeResource`; `departments/tree` manager; `GET employees/{id}/schedule` | Typed; manager from the department tree; salary for the employee and HR only. |
| Wiring #2 | done | `GET employees/{id}/overview` | 11 parts (profile, contracts, documents, leave_balances, custody, schedule, job_history, evaluations, warnings, thank_you_letters, request_history); a part you can't see is absent. |
| Wiring #3 | done | `POST me/photo` | Your own photo only; must be a real image; audited. |
| Wiring #4 | done | `PATCH me/profile {phone, address}` | Other keys ignored; email only through the confirm-email flow; audited. |
| Wiring #5 | already solved | `GET attendance/department?from=&to=&status=&employee_id=` | Range ≤ 93 days; `status` filter added for this pass. |
| Wiring #6 | already solved | `POST attendance/corrections` with a `reason`, or a `problem` memo | No separate "disputed absence" flow (owner); see FRONTEND_GUIDE §3.8. |
| Wiring #7 | already solved | `GET contracts?status=&ends_before=&employment_type=` | HR only (F5). |
| Wiring #8 | done | `GET circulars/{id}/recipients` | Rows carry `department: {id, name}`; `meta.acknowledged` and `meta.recipients` for the whole circular. |
| Wiring #9 | done (counts) · later (trends) | `GET dashboard` | Per-viewer widgets, each count equal to its linked list; previous-period change and trends come after go-live. |
| Wiring #10 | done | `POST employees` with an optional `contract` block | Same rules and rights as `POST employees/{id}/contracts`, one transaction (errors under `contract.*`). |
| Memoranda #1 | already solved | `MemoResource`, `IssueResource` | `history` and `approval` are typed. |
| Memoranda #2 | done | `employee.department` on memo rows; `GET memos?type=problem&status=` | The author's department; managers list their team's memos with the filters. |
| Memoranda #3 | already solved | `POST memos` multipart `attachments[]` | Up to 5 files, the usual upload rules. |
| Memoranda #4 | already solved | `GET issues?status=` | The issues list exists (paginated). |
| Warnings #1 | done | `respond` / `propose` / `decide` / `dismiss` bodies | Now documented in the OpenAPI. |
| Warnings #2 | already solved | `employee_document_id`, `attachments` | Download through `documents/{id}/download` and `attachments/{id}/download` (signed). |
| Warnings #3 | already solved | `GET warnings?employee_id=` | Scoped to what you may see. |
| Warnings #4 | already solved | `abilities.decide` | The CEO decides cases about the Deputy (V18); drop the role check and use the flag. |
| Evaluations #1 | already solved | `EvaluationResource` | `scores`, `attendance`, `employee_comment` and the 8 `abilities` are typed. |
| Evaluations #2 | already solved | `PUT …/scores`, `POST …/comment`, `POST …/reassign` | Bodies documented. |
| Evaluations #3 | already solved | `GET performance/consistency` | `departments` and `evaluators` are typed (completion + `uniform_grades`, no grades). |
| Evaluations #4 | already solved | `GET employees/{id}/evaluations/summary?year=` | `{data: YearSummaryResource \| null}`. |
| Evaluations #5 | already solved | `GET/POST evaluation-criteria`, `PATCH evaluation-criteria/{id}` | Criteria management exists. |
| Department reports #1 | already solved | `DepartmentReportResource.data` | Sections typed. |
| Department reports #2 | already solved | `PATCH department-reports/{id} {manager_notes}` | Body documented. |
| Department reports #3 | already solved | `GET department-reports?cycle_id=&department_id=&status=`, `GET department-reports/{id}` | HR (`department_reports.view_all`) compares by cycle and department with these filters. |
| Department reports #4 | already solved | — | `performance.monitor` is the **Deputy CEO's only** (H-10); remove it from HR in your role map. |
| Complaints #1 | already solved | complaint resources, `accused-options`, `level-preview`, dashboard | Typed; the views are a union with the discriminator `viewer_role`. |
| Complaints #2 | already solved | attachments, `assign`, `…/access-log`, `complaint-delegations`, `complaints/stats/monthly` | The endpoints exist; `related_complaint_id` is `null` unless you may see that complaint. |
| Complaints #3 | already solved | `accused-options` | A complaint naming the CEO goes to the Deputy alone; naming both is refused (V2, V17). |
| Complaints #4 | already solved | `GET complaints?level=&overdue=1&status=&scope=` | The filters exist. |
| Frontend follow-ups #1–#4 | — (frontend) | `leave-calendar?department_id=` for #4 | Nothing for the backend; the calendar already filters by department. |
| Settings & hierarchy #1 | already solved (fixed rules) | — (not `settings` keys) | Evaluation cycles follow the calendar month (no start day); a renewal case opens 30 days before the contract ends (requirements PDF) and its decision is due 5 working days later. Fixed for go-live (owner, 2026-11-23); don't offer them in the settings UI. |
| Settings & hierarchy #2 | already solved | `departments` (`parent_id`, `manager_employee_id`) + `approval-chains` | No second hierarchy: the department head and the tree come from the departments; `approval-chains` (approver kind / role) cover all approval routing. |
| Custody on the employee record #1 | done | `handover.handed_over_by {id, name}`, `handover.handed_over_at` on custody records | Who handed the item over and when; same visibility as the record; `null` for old rows. |
| Backend observation | done | every `/api/*` | Answers JSON (401 / 403 / 404 / 422 …) whatever the `Accept` header (was 500 for guests without `Accept: application/json`). |

## Added 2026-11-23 (hr-front's file, rows not in the first list)

| # | Request | Status | Answer |
|---|---|---|---|
| OBS-1 | Unauthenticated `/api/*` without `Accept: application/json` → 500 (backend observation) | ✅ done | Every `/api/*` request answers JSON (401, 403, 404, 422, …) whatever the `Accept` header. |
| W-9b | Dashboard: totals with previous-period change, trend, by department | ⏸ after go-live (not blocking) | Today's dashboard gives current counts per viewer (each linked to its list); trends and period comparisons come later. |
| FU-1…FU-4 | Frontend follow-ups (MSW handlers, decision-log links, calendar department filter) | ℹ️ info (frontend) | Nothing for the backend; `leave-calendar` already accepts `department_id`. |

Note: hr-front numbers the evaluation and department-report rows differently (its EV-4 = year summary, DR-4 = HR's `performance.monitor`); both are covered above (EV-4 / EV-5 / DR-3).

## Cross-cutting build item

| # | What | Why |
|---|---|---|
| R-1 | **Every `POST` / `PUT` / `PATCH` with input has a typed request body** in the OpenAPI, and the lint test (`OpenApiSchemaTest`) fails otherwise. | Closes B2-5, B4-4, WA-1 and any similar gap at once. |

## Build summary

All built (2026-11-23): RN-1, B1-2, B1-3, B1-4, B2-2 / B3-4, B2-4, B3-2 (+ B3-2b request history), B3-5, B4-1, B4-3, W-2, W-3, W-4, W-8, W-10, ME-2, R-1; W-9 in Phase 11 group 2.
The auditor reviews the security-relevant ones and writes their tests first: B1-3, B1-4, B2-2, B2-4, B3-2, B4-1, W-2,
W-3, W-4, W-10.
