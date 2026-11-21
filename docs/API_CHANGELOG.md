# API Changelog (for hr-front)

Changes to the `/api/v1` contract that the frontend must follow. The live, complete reference is the Swagger UI at
`/docs/swagger` (not in production).

## 2026-11-21: Endpoint gaps closed (PDF §1 files, accounts, custody, warnings)

New endpoints only (nothing changed or removed). Details in `docs/FRONTEND_GUIDE.md` and Swagger.

| Endpoint | Who | Notes |
|---|---|---|
| `GET approvals/decisions` (`request_type`, `decision`, `from`, `to`, `user_id` \| `employee_id`) | Own; others for `requests.view_all` or a manager above that person | The approvals / rejections a user made (incl. as delegate). Notes only for the decider and `requests.view_all`. |
| `GET employees/{id}/request-history` (`type[]`, `status`, `from`, `to`, `per_page`, `cursor`) | The employee, their managers, `requests.view_all`; per-type viewers see only their types; others 404 | One cursor-paginated timeline of 7 request types (never complaints, reasons or attachments). |
| `GET memos?employee_id=` | Within what you already see | New filter. |
| `GET users/{id}` · `POST users/{id}/deactivate` · `POST users/{id}/activate` | HR (employee accounts), system admin (others), **only the owner** for ceo/owner accounts; never yourself | Disabling logs out everywhere; never the last active system admin / owner; a terminated employee's account can't be re-enabled. |
| `GET custody` · `GET custody/{id}` · `GET custody-returns` (`status=pending_decision\|decided`) | `custody.view_all`; detail also for the holder and their managers; returns also `custody.write_off` | The damaged-returns queue for Administration (oldest first). |
| `POST warnings/{id}/dismiss` `{reason}` | HR (`warnings.manage`) | Only a manager's recommendation still `recommended`; new status `dismissed`; the manager is notified, the employee never sees it. |

## 2026-11-20: Phase 7 (new endpoints)

All under `/api/v1`, Bearer token. Full shapes in Swagger. Numbers are per year: `TL-` thank-you, `WR-` warnings,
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

## 2026-11-20: Phase 6 (new endpoints)

| Area | Endpoints | Who | Notes |
|---|---|---|---|
| Criteria | `GET evaluation-criteria` (`include_inactive=1`) · `POST evaluation-criteria` · `PATCH evaluation-criteria/{id}` | List: anyone. Write: `performance.manage` (administration). | Changes apply from the next cycle (open cycles keep their snapshot). |
| Evaluations | `GET evaluations` (`scope=mine\|to_evaluate\|all`, filters cycle/department/employee/status/year/month) · `GET evaluations/{id}` · `PUT …/{id}/scores` · `POST …/{id}/submit` · `/exclude` `{reason}` · `/reopen` `{reason}` · `/reassign` `{evaluator_employee_id}` · `/acknowledge` · `/comment` `{comment, is_objection}` · `/hr-response` `{response}` | Fill/submit/exclude: the evaluator (Administration for top-level managers). Reopen/reassign: `performance.manage`. Acknowledge/comment: the employee. HR response: `evaluations.respond` (hr). | **Visibility:** the employee (only once submitted), their managers and Admin/HR; anything else is **404**. Never one's own form as evaluator/HR. Grades 1–5 with `grade_label`; `attendance` is live on drafts, frozen at submission. Comment/objection once, within 5 working days of (re)submission. Reopen only until acknowledged and never in a frozen year (422); on reopen the earlier comment/response move to `comment_history`. |
| Year summary | `GET employees/{id}/evaluations/summary?year=` | The employee, their managers, Admin/HR (others 404) | `data: null` until generated; averages per criterion + overall, word + number; frozen after December. |
| Consistency | `GET performance/consistency?year=&month=` | `performance.monitor` (administration, hr, auditor) | Completion per department and evaluator, grade distribution per evaluator (null under 3 graded forms), `uniform_months` (3+ identical forms). Never individual grades. |
| Cycles | `GET performance/cycles` · `GET performance/cycles/{id}` | `performance.monitor` | Per department: evaluations done/total, report status, complete, **Late** flag. |
| Department reports | `GET department-reports` · `GET department-reports/{id}` · `PATCH …/{id}` `{notes}` · `POST …/{id}/refresh` · `POST …/{id}/submit` | View: `department_reports.view_all` (administration, hr) or the department's managers (subtree). Edit/refresh/submit: the department's manager. | Sections are a compiled snapshot (attendance, leave, pending requests, evaluations x/y, custody, circular acknowledgments); refresh while draft; frozen at submit. |
| Web Push | `GET push/vapid-public-key` · `POST push-subscriptions` · `DELETE push-subscriptions` | Any logged-in user | Send `PushSubscription.toJSON()`; `enabled: false` (key null) when the server has no VAPID keys. Unsubscribe on logout. Every in-app notification is pushed; complaint, warning and evaluation notifications push only a generic text + link (nothing private on lock screens). |

## 2026-11-20: Phase 5 (new endpoints)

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

## 2026-11-20: Phase 4 (new endpoints)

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

## 2026-11-19: Phase 2 (new endpoints)

All under `/api/v1`, Bearer token. Full request/response shapes in Swagger (`/docs/swagger`).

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

- Swagger UI: `/docs/swagger`. Raw OpenAPI: `/docs/api.json`.
