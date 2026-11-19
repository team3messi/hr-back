# Roadmap Decisions: Phases 2–8

> Big-picture question round held 2026-11-19, after Phase 1. Each phase still gets its own detailed plan
> (with its own questions) before it starts. Every default below is editable by HR / Administration.

## Phase 2: Approval workflow, leave and requests

| # | Topic | Decision |
|---|---|---|
| R1 | Leave types | Annual (اعتيادية), sick (مرضية), unpaid (بدون راتب), maternity (أمومة). |
| R2 | More types | HR can add new leave types from the admin panel, each with its own rules. |
| R3 | Annual entitlement | Default **21 days**, editable by HR. |
| R4 | Entitlement differences | A default per employment type, plus a per-employee override. |
| R5 | Accrual and leave year | **Monthly accrual** (21/12 per month) within the **calendar year**. |
| R6 | Unused annual leave | Carried over up to a limit. |
| R7 | Carry-over limit | **Max 10 days**, no use-by deadline. |
| R8 | Hourly leave (الزمنية) | **Monthly hour quota**; unused hours don't carry over. |
| R9 | Hourly-leave limits | **3 hours per month**; one request is 30 minutes minimum, 3 hours maximum. |
| R10 | Half days | Annual leave can be taken as half days. |
| R11 | Sick leave | Separate balance of **14 days/year**, no carry-over; a medical report is required for more than 1 day. |
| R12 | Maternity leave | Female employees; **98 calendar days** (14 weeks) per birth, paid (verify with HR/legal); supporting document required. |
| R12b | Unpaid leave | No balance; approved case by case; max 30 working days per request. |
| R12c | Counting | Weekends and holidays inside annual/sick/unpaid leave are not deducted (working days). Maternity counts calendar days. |
| R13 | Negative balance | **Not allowed.** Pending requests reserve their days. |
| R14 | Balance for future leave | The balance **earned by the leave date** counts (accrual up to then + carry-over − other approved/pending leave). |
| R15 | Approval chain for leave | Department manager → **HR** (final). A manager's own request goes to their superior first (parent manager, or Administration for a top-level department). |
| R16 | Cancelling | Pending: the employee can withdraw. Approved: cancellable by the employee only before the first leave day (days return; HR notified). After the start, only HR can shorten it. |
| R17 | Inactive approver | Reminder after **2 working days**; escalation to the next level after **3 working days**. |
| R18 | Delegation | A manager delegates to **one person for a date range**; the delegate acts "on behalf of" (logged); the manager can still act. HR can set a delegation for an absent manager. |
| R19 | Manager on leave without a delegate | Requests go **automatically to the next level**. |
| R20 | Notifications | Phase 2: **in-app + email**. Browser/phone push in Phase 6. SMS later. |
| R21 | Other requests in Phase 2 | **Administrative need** (Employee → Manager → Administration) and **fault/damage reports** (tracked by Administration). Store-item requests come in Phase 4, fingerprint corrections in Phase 3. |

## Phase 3: Attendance

| # | Topic | Decision |
|---|---|---|
| A1 | Device | **ZKTeco**, network-capable. |
| A2 | Hosting | **Cloud / external server** (open question C7 answered). |
| A3 | Getting punches | The device **pushes** punches to the server (ZKTeco ADMS / "Cloud Server" mode), with **file import** as a fallback. ⚠️ To verify on the device: Communication menu → ADMS / Cloud Server support. |
| A4 | Lateness and absence | 10-minute grace for check-in and check-out; beyond it, lateness counts from the shift start. A working day with no punch and no leave/holiday = absent. A single punch = "incomplete" (correction requested). First punch = in, last punch = out; night-shift punches up to the next morning belong to the start day. Approved hourly leave covers lateness / early leave. |
| A5 | Fingerprint correction | Employee → department manager → HR, within 3 working days. |
| A6 | Overtime | **Recorded only** (shown in attendance and reports), with no approval or pay calculation yet. |

## Phase 4: Store and custody

| # | Topic | Decision |
|---|---|---|
| ST1 | Who runs the store | New 8th role **`storekeeper`**, assigned by Administration (Administration keeps full access). |
| ST2 | Items and stock | Items with category, unit, current stock and minimum level (low-stock alert). Stock-in and stock-out movements are logged. Stock is deducted **only at handover**, and never goes below zero. |
| ST3 | Consumable vs returnable | A consumable handover is final. A returnable asset handover creates a **custody** record that must be returned or written off. |
| ST4 | Custody | Personal custody is in the employee's name, with a signed handover record. Shared custody is in the department's name: the manager appoints a follow-up person, with periodic inventory counts on Administration's schedule. On termination, HR sees open custody items (a warning, not a block). Fault reports can link to a custody item. |

## Phase 5: Complaints

| # | Topic | Decision |
|---|---|---|
| CP1 | Anonymity | **No anonymous complaints.** The complainant is visible to the handler only (per the 3 levels). |
| CP2 | Overdue | Not closed within **10 working days**. Normal and confidential complaints then escalate to the Administration & HR director (a person designated in settings), **never to the CEO**. |
| CP3 | Outcome | The employee sees the status and the handler's closing note, and can comment while the complaint is open. A closed complaint cannot be reopened; a new complaint can reference it. |

## Phase 6: Evaluations, reports, reminders

| # | Topic | Decision |
|---|---|---|
| EV1 | Grading scale | **5 levels in words** per criterion: ممتاز / جيد جداً / جيد / مقبول / ضعيف (stored as 1–5 for the year-end summary). |
| EV2 | Objection | Saved with the evaluation; **HR is notified** and may add a written response. Grades don't change automatically. |
| EV3 | Push notifications | Browser/phone push is added in this phase (R20). |

## Phase 7: Contracts, thank-you letters, warnings, circulars, memos

| # | Topic | Decision |
|---|---|---|
| L1 | Letters | **Both**: the system generates a numbered Arabic PDF draft from an HR-editable template, then the signed copy is uploaded. (A PDF package will be proposed and approved before installing.) |
| L2 | Warning levels | **Three levels**: لفت نظر (note), إنذار (warning), إنذار نهائي (final warning). HR proposes, Administration approves (spec flow); history appears in the employee file. |

## Phase 8: Payroll

| # | Topic | Decision |
|---|---|---|
| P1 | Scope | **Not in v1.** Decided after Phase 7, in its own question round with HR/finance. Phase 1 already hides financial fields; Phase 3 records lateness and overtime for later use. |
