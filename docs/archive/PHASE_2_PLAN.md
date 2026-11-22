# Phase 2 Plan: Approval Workflow, Leave and Requests

**Status:** ✅ Built and integrated (2026-11-19). 1365 tests passing.
**Business decisions:** `docs/archive/ROADMAP_DECISIONS.md` (Phase 2: R1–R21, D1–D11) plus the design decisions in section 1 below.
**Technical design:** proposed by worker 3, reviewed by the lead.

---

## 1. Design decisions (answered by the project owner, 2026-11-19)

| # | Topic | Decision |
|---|---|---|
| E1 | Same person on two steps | **Not allowed.** If a step would go to someone who already approved an earlier step, it goes to another user with that role (or Administration). |
| E2 | Last-resort approver | If the only possible approver is the requester: **CEO**; if there is no CEO user either, submission fails with a clear error. |
| E3 | Part-time day counting | Only the employee's **own scheduled days** are deducted. |
| E4 | Holiday added after approval | **Refunded automatically** (also when the weekend setting changes); employee and HR notified. |
| E5 | Sick-leave privacy | The manager sees dates, days, status and "report attached: yes/no", but **not the file and not the reason text** (employee, HR and Administration only). The medical report may be uploaded after submission; the manager can approve their step without it, but **HR cannot give final approval until it is attached** (HR reminded). |
| E6 | Termination | Accrual stops after the termination month. Pending requests and approved leave after the termination date are **cancelled automatically** (approvers notified). HR sees the remaining balance at termination. |
| E7 | Notification language | Each account remembers its language (default Arabic), set from the app language at login and changeable in the profile; emails and in-app notifications use it. |
| E8 | Leave calendar | Managers (their subtree), HR and Administration only. Managers see "on leave" without the type for sick/maternity. |
| E9 | Engine details | One chain per request type (all leave types including hourly share manager → HR). Escalation goes to the next manager up, then Administration; the clock restarts at each level, in whole working days. New approver, previous approver and requester are notified. Manager on leave (R19): checked when a step is assigned and every morning; only full/half-day leave counts as absent. On-behalf submission skips the manager step whenever the submitter has manager rights over the employee. Delegate = any active employee except the manager, dates from today, created/revoked by the manager or HR, one at a time. Administrative need: Administration completes it (optional note) or rejects it (reason required). |
| E10 | Balance details | A month's accrual is usable from the 1st; December absorbs rounding. Future leave = earned by the leave date minus all other approved/pending leave that year. A next-year request counts only next year's accrual. Sick: 14 days on 1 January, pro-rated for new hires (to 0.5). Part-time pro-rated by weekly scheduled hours, recalculated monthly. The carry-over job re-runs and posts corrections when old-year leave is cancelled. Opening balance = balance at go-live; accrual is posted only for later months. Unpaid leave has no precondition. |
| E11 | Leave request details | Hourly leave in 15-minute steps, anywhere inside the shift. HR may shorten approved leave to any end date ≥ start (past included; removed days are refunded); extending = a new request. Maternity: fixed 98 calendar days, one request, document required at submission. Fault reports: "their manager" = current manager(s) of the recorded department (subtree); the reporter cannot reopen. |
| E12 | New permissions | `leave_types.manage` (hr), `leave.view_all` (hr, administration), `leave_balances.manage` (hr), `leave.record_any_date` (hr), `approval_chains.manage` (administration), `delegations.manage` (hr), `requests.view_all` (hr, administration), `fault_reports.manage` (administration). |
| E13 | HR recording leave (D7) | HR-recorded leave is **approved immediately** (no chain), marked "recorded by HR", audited; employee and manager notified; balance and eligibility rules still apply, timing rules don't. |
| E14 | Full refund after a holiday | A request whose every day became a holiday is **kept** (status unchanged, 0 days deducted), with the refund on its timeline. |
| E15 | Rule conflict E1 vs E2 | Only when nobody else is left (no other eligible user and no CEO account), the same person may approve a later step; the timeline records "no other approver available". Requests never get stuck; requesters never approve their own request. |
| E16 | Approver roles in chains | Only **hr, administration, ceo, deputy_ceo**. auditor, system_admin and owner can never approve. |
| E17 | Deputy CEO | New 8th role **`deputy_ceo`** (معاون المدير التنفيذي): an executive approver with the CEO's default permissions, separate from the read-only `auditor` (المراجع) of the PDF. Not part of the last-resort fallback. |

---

## 2. Modules

| Module | Responsibility | Depends on |
|---|---|---|
| **Workflow** | Approval chains (Administration-editable), request instances with **snapshotted** steps (D1), approver resolution, decisions, delegations, timeline, reminders/escalation, "pending my action" inbox | Organization, Employees, Identity, Calendar |
| **Leave** | Leave types and rules, entitlements (defaults per employment type and per-employee overrides), balance ledger, balance calculator, accrual/grant/carry-over/completion jobs, day and hourly requests, leave calendar, team balances | Workflow, Calendar, Employees, Documents |
| **Requests** | Administrative needs (approval flow) and fault reports (own status flow), attachments | Workflow, Employees |
| **Notifications** | In-app notifications (Laravel `notifications` table) and queued email, per-user language; reacts to events only | listens to all |

The engine knows nothing about leave: request types plug in through an `Approvable` contract
(`onFinalApproval`, `onRejected`, `onCancelled`) and the engine emits events (`StepActivated`, `StepDecided`,
`InstanceApproved`, `InstanceRejected`, `InstanceCancelled`, `StepReminded`, `StepEscalated`). No dependency cycles.

---

## 3. Data model (new tables)

**Workflow:** `approval_chains`, `approval_chain_steps` (department_manager or role step, per-step reminder/escalation
days), `approval_instances` (subject, requester, real submitter, status, current step), `approval_instance_steps`
(snapshot + resolved approver + decision + "on behalf of" + precomputed remind/escalate times), `approval_events`
(append-only timeline, protected by a trigger like `audit_logs`), `delegations`.

**Leave:** `leave_types` (typed rule columns: unit, counting, balance mode, half days, carry-over max, per-request
limits, gender, attachment rules, timing rules, system flag), `leave_entitlement_defaults` (per employment type),
`employee_leave_entitlements` (per-employee overrides with effective dates), `leave_balance_entries` (append-only
ledger: opening, accrual, grant, carry-over, forfeit, adjustment, refund), `leave_requests`, `leave_request_days`
(one row per counted day: the source of truth for consumption, overlaps and refunds).

**Requests:** `request_attachments` (with the "restricted" flag for medical files), `administrative_needs`,
`fault_reports`, `fault_report_status_changes`.

**Other:** Laravel `notifications` table; `users.locale` (E7).

**Balance rule:** balance at date D = ledger credits up to D + projected accrual up to D − all active request days
that year. Pending days count, so they reserve balance (R13). Withdrawn, rejected or cancelled requests simply
deactivate their days. **Concurrency:** every operation on one employee's leave runs under a per-employee lock,
with a database uniqueness backstop against double-booking the same day.

The full ERD is added to `docs/ERD.md` in Stage 1.

---

## 4. API overview (`/api/v1`)

| Area | Endpoints |
|---|---|
| Leave types and entitlements | list/create/update leave types; defaults per employment type; per-employee overrides |
| Balances | employee balances at a date; balance history; opening balance; adjustments; team balances (managers) |
| Leave requests | quote (dry run: days and balance before/after); list/show (with steps and timeline); submit (own, on behalf, or HR any date); withdraw; cancel; shorten (HR); attachments; leave calendar |
| Workflow | "pending my action" inbox; approve / reject a step; approval chains (Administration); delegations |
| Requests | administrative needs (list/submit/show/withdraw); fault reports (list/submit/show/change status); attachment downloads via 5-minute signed links |
| Notifications | list (unread filter), unread count, mark read, mark all read |
| Profile | set my language (E7) |

Every endpoint gets feature tests for each role (allowed / forbidden) and appears in the Swagger UI (`/docs/swagger`).

---

## 5. Scheduled jobs

| Job | When |
|---|---|
| Workflow deadlines (reminders and escalations) | every 15 minutes |
| Manager-absence rerouting (R19) | daily 00:05 |
| Monthly accrual (idempotent, catches up) | 1st of each month 00:10 |
| Yearly grants (sick) and carry-over | 1 January 00:30 |
| Complete finished leave | daily |

---

## 6. Execution plan (lead + 3 workers)

**Stage 1 (lead, shared files):** all migrations and the ERD; enums; (models and factories: each worker for its own module at the start of wave A, factory code applied by the lead); permissions with default
roles; new audit actions; seeders (5 system leave types, entitlement defaults per D8, default chains:
leave = manager → HR, administrative need = manager → Administration); append-only triggers; the `Approvable`
contract and event classes; scheduler entries; module skeletons; attachment storage service; `users.locale`.

**Stage 2, wave A (parallel):**
- **W1, Workflow engine:** resolver, submit/approve/reject/cancel, delegations, inbox, chain administration,
  deadlines job, rerouting, timeline.
- **W2, Leave core:** leave types, entitlements, balance calculator and ledger, jobs, day and hourly counting, quote.
- **W3, Requests and notifications:** fault reports, attachments, notifications module (endpoints, mails, listeners).

**Stage 2, wave B (after the engine is in):**
- **W2:** leave requests on the engine (submit/withdraw/cancel/shorten, D5 copy, E5 privacy, calendar, team balances,
  holiday refund E4, termination E6).
- **W3:** administrative needs on the engine (incl. on-behalf).
- **W1:** hardening + an end-to-end leave flow test.

**Cross-reviews:** each module is reviewed read-only by another worker before integration (this found real bugs in
Phase 1).

**Stage 3 (lead):** integration, docs, Swagger check, full quality gate, push.

---

## 7. Testing focus

- Approver resolution: tree walk, manager = requester, manager on leave, delegation, conflict of interest (D3, E1, E2).
- Escalation and reminders on working days; snapshot chains (D1).
- Balances: accrual, future-date projection, carry-over, part-time, half days, hourly quota, opening and adjustments.
- No double-spending under concurrency; refunds (cancel, shorten, holiday added).
- Privacy: managers never see medical files or sick-leave reasons; leave calendar visibility.
- Notifications in the user's language.
