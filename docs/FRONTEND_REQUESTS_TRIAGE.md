# Frontend backend requests: triage (2026-11-22)

**Source:** hr-front's `docs/BACKEND_REQUESTS.md` (not on git yet; the owner copied the list). It was written **before**
Phase 10 was pushed, so many rows are already solved. Every answer below was checked against the code and the
regenerated `docs/openapi.json` (typed, one tag per module).

**Status:** ✅ **solved** (by Phase 10 or already there) · 🔨 **to build** (the auditor writes the tests first for anything
security-relevant) · ⛔ **refused** · ℹ️ **info** (nothing to do now).

## Batch 1: auth, complaint access log

| # | Request | Status | Answer for the frontend |
|---|---|---|---|
| B1-1 | `POST auth/ack-security-notice` | ⛔ refused (owner) | Someone who took over the account could dismiss it before the owner sees it; the notice clears only on a password change. |
| B1-2 | `confirm-email`: return the masked address + a machine code | 🔨 build | Will answer `{data: {code: "email_confirmed", email_masked: "a***@x.com"}}` (+ the localized `message`). |
| B1-3 | `complaint-access-logs`: `from`, `to`, `action` filters | 🔨 build (auditor first) | Filters only narrow what you already see; never by user (V23). |
| B1-4 | `complaint-access-logs`: per-reference summary | 🔨 build (auditor first) | `GET complaint-access-logs/summary`: per opaque reference, entry count and last access; no complaint data, no per-user totals (V16 / V23). |
| B1-5 | Confirm-email link format | ✅ solved | `{FRONTEND_URL}/auth/confirm-email?token=…` (`HR_CONFIRM_EMAIL_PATH`). |

## Batch 2: organization, terminations, delegations, decisions

| # | Request | Status | Answer |
|---|---|---|---|
| B2-1 | Type `EmployeeResource` | ✅ solved (A1) | Fully typed; the name fields are `name` (request language), `full_name_ar`, `full_name_en`. |
| B2-2 | `GET employees/options?search=` | 🔨 build (owner: minimal) | `id`, `employee_number`, `name` of **active** employees only, no other field; scoped to who you may pick; throttled. |
| B2-3 | `GET delegations`: paging and 403 / empty behaviour | ✅ solved (doc) | Paginated (`per_page`); `delegations.manage` sees all, a manager sees the delegations they gave or received; others get an empty list. Documented in the guide. |
| B2-4 | `GET termination-requests/{id}` | 🔨 build (auditor first) | Same visibility as the list rows (404 otherwise), same `abilities`. |
| B2-5 | `reject` body | 🔨 build (bodies, see R-1) | `{note}` required; documented. |
| B2-6 | `requested_by.id`: user or employee? | ✅ solved (doc) | The **user** id (the HR member's account) + `name`. |
| B2-7 | Type the `terminate` 200 body | ✅ solved (A1) | `EmployeeResource`; protected accounts answer **202** with the termination request. |
| B2-8 | `approvals/decisions` enums | ✅ solved (A1) | `request_type` = `RequestType` enum, `decision` = `approved` \| `rejected`. |
| B2-9 | `departments/tree`: manager | ✅ solved | Each node has `manager: {id, name} \| null` (`id` = the manager's employee id). |

## Batch 3: approval chains, leave admin, administrative needs

| # | Request | Status | Answer |
|---|---|---|---|
| B3-1 | Chain / instance `steps`, `timeline` typed | ✅ solved (A1) | Typed objects (the lint test fails on untyped arrays). |
| B3-2 | One masking shape for restricted leave types | 🔨 build (owner; auditor first) | Everywhere: `leave_type: {id: null, code: null, name: "Leave", unit}`; never `null`. |
| B3-3 | Type `leave-balances` items + masked variant | ✅ solved (A1) | `balances: list<BalanceResource>`; the masked variant follows B3-2. |
| B3-4 | Picker for on-behalf administrative needs | 🔨 build | Same as B2-2. |
| B3-5 | `administrative-needs`: `search`, `from`, `to` | 🔨 build | Filters only narrow the scope. |
| B3-6 | Leave-type form lookups | ✅ solved | `GET document-types` for `attachment_document_type_id`; `gender` is the typed enum in `SaveLeaveTypeRequest`. |
| B3-7 | `leave-balances/history` | ℹ️ info | Typed (A1); the real body is Laravel's flat page. |

## Batch 4: devices, quarantine, letters, renewals

| # | Request | Status | Answer |
|---|---|---|---|
| B4-1 | Release / void body; void reason | 🔨 build (owner; auditor first) | Own request bodies; **void requires a `reason`** (audited); release takes none. |
| B4-2 | Type `meta.offline_period` | ✅ solved (A1) | Typed and always present (`null` without `device_id`). |
| B4-3 | Employee and device names on quarantined rows | 🔨 build | `employee: {id, name}` and `device: {id, name}` on quarantined punch rows (same visibility). |
| B4-4 | `PATCH thank-you-letters/{id}` body | 🔨 build (R-1) | Documented body. |
| B4-5 | Open a renewal's `letter_document_id` | ✅ solved (doc) | `GET documents/{id}/download` → signed `url` (same rules as other documents). |

## Wiring pass

| # | Request | Status | Answer |
|---|---|---|---|
| W-1 | `EmployeeResource` typed; manager, schedule, salary | ✅ solved (A1, F6) | Typed; `current_salary` optional (employee + HR); manager = the department tree's `manager`; schedule = `GET employees/{id}/schedule`. |
| W-2 | One call for the record tabs | 🔨 build (owner: aggregate; auditor first) | `GET employees/{id}/overview`: each part applies its own permission and masking; a part you may not see is absent (not empty, not 403). |
| W-3 | Own photo | 🔨 build (owner; auditor first) | `POST me/photo`: own photo only, audited. |
| W-4 | Own contact edit | 🔨 build (owner; auditor first) | `PATCH me/profile`: whitelist **phone, address** (+ photo via W-3); never email (G-41 flow); audited. |
| W-5 | Cross-employee attendance range | ✅ solved (F4) | `GET attendance/department?from=&to=`. |
| W-6 | Disputed absence / wrong time | ✅ solved (doc) | No new flow: a fingerprint correction with a reason, or a `problem` memo (FRONTEND_GUIDE §3.8). |
| W-7 | All contracts | ✅ solved (F5) | `GET contracts` (HR). |
| W-8 | Circular recipients: department name + counts | 🔨 build | `department: {id, name}` per row; `meta.acknowledged` / `meta.total`. |
| W-9 | Dashboard | 🔨 building (Phase 11 group 2, F1) | In progress, auditor's tests first. |
| W-10 | `POST employees` with the contract in the same call | 🔨 build (lead recommendation) | An optional `contract` block, same validation and rights as `POST employees/{id}/contracts`, one transaction (no half-created employee). |

## Memos, warnings, evaluations, department reports, complaints

| # | Request | Status | Answer |
|---|---|---|---|
| ME-1 | Type memo / issue history and approval | ✅ solved (A1) | Typed. |
| ME-2 | Author's department; managers list team problem memos | 🔨 build (small) | `employee.department` on `EmployeeSummaryResource`; managers already list their team's memos (`type`, `status` filters). |
| ME-3, ME-4 | Memo attachments, issues list | ℹ️ info | Exist; build the UI when ready. |
| WA-1 | Type respond / propose / decide / dismiss bodies | 🔨 build (R-1) | Documented bodies (`propose` and `dismiss` have none in the spec today). |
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

## Cross-cutting build item

| # | What | Why |
|---|---|---|
| R-1 | **Every `POST` / `PUT` / `PATCH` with input has a typed request body** in the OpenAPI, and the lint test (`OpenApiSchemaTest`) fails otherwise. | Closes B2-5, B4-4, WA-1 and any similar gap at once. |

## Build summary

🔨 B1-2, B1-3, B1-4, B2-2 / B3-4, B2-4, B3-2, B3-5, B4-1, B4-3, W-2, W-3, W-4, W-8, W-10, ME-2, R-1 (+ W-9 in Phase 11).
The auditor reviews the security-relevant ones and writes their tests first: B1-3, B1-4, B2-2, B2-4, B3-2, B4-1, W-2,
W-3, W-4, W-10.
