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
| R10 | Half days | ~~Annual leave can be taken as half days.~~ **Reversed 2026-11-20 (T14): no half-day leave.** |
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

### Phase 2 detailed decisions (2026-11-19)

| # | Topic | Decision |
|---|---|---|
| D1 | Who edits approval chains | **Administration**. Changes apply to NEW requests only; in-progress requests keep their chain. Audited. |
| D2 | Rejection | A **reason is required**; a rejection at any step **ends** the request (the employee can submit a new one). Approval notes are optional. |
| D3 | Conflict of interest | **Nobody approves their own request**, at any step. If the requester is the only user with the step's role (e.g. the only HR user), the step goes to Administration. |
| D4 | Manager tools (v1) | "Pending my action" inbox, team leave balances, department leave calendar, and **submit on behalf** of an employee (real submitter recorded, employee notified; the manager's own approval step is skipped). |
| D5 | Attachments | Stored on the request, and **copied to the employee's documents** on approval (document type set per leave type). |
| D6 | Medical reports | **Department managers cannot open them** (they see "attached: yes/no" + dates); HR verifies. |
| D7 | Timing | Annual: at least 1 working day ahead, no past dates. Hourly: same day (before, or afterwards the same day), inside shift hours. Sick: up to 3 working days after the period ends. Maternity/unpaid: before the start. No overlaps. HR can record leave for any date (audited). |
| D8 | Entitlement per employment type | Permanent / fixed-term: 21 annual, 14 sick, 3 h/month. Part-time: same, pro-rated by scheduled hours. Trainee: 0 annual, 7 sick, 3 h/month. New hires accrue from the hire month if hired on or before the 15th. |
| D9 | Opening balances | HR enters each employee's opening balance once; later **manual adjustments (+/−) with a required reason**, audited, shown in the balance history. |
| D10 | Administrative need & fault report | Admin need: title, description, optional attachment; Employee → Manager → Administration; Administration completes it (with a note) or rejects it (with a reason). Fault report: what (free text, a custody item later), location, description, optional photo; **no approval chain**, goes straight to Administration; Open → In progress → Resolved (or Closed: not a fault); the reporter and their manager see the status. |
| D11 | Statuses and reminders | Awaiting department manager / Awaiting HR (or Administration) / Approved / Rejected / Cancelled / Completed (leave: automatically after its last day). Manager step: reminder after 2 working days, escalation after 3. Final step (HR/Administration): reminder after 2 working days, no escalation. Each step records who acted, when, the note, and "on behalf of". |

### Interns / trainees (2026-11-19)

| # | Topic | Decision |
|---|---|---|
| I1 | Model | Interns are the employment type **`trainee`** (contractual status), independent of working hours. |
| I2 | Leave eligibility | **Explicit per employment type**, editable by HR (an "allowed" switch per leave type × employment type). Trainee defaults: sick 7 days ✅, hourly 3 h/month ✅, unpaid ✅, annual ❌, maternity ❌ (⚠️ verify legally; HR can enable it). A non-eligible request gets a clear error, and the type is hidden from that employee's form. |
| I3 | Pro-rating | By the employee's **actual schedule**, whatever the employment type (replaces "part-time only" in D8). A full company schedule = no pro-rating. |
| I4 | Conversion | The employment type is kept in the **dated job history**. Accrual uses the type in effect each month (an intern converted in July: Jan–Jun as trainee, then permanent). |
| I5 | Termination month | Mirrors the hire rule: leaving on or after the 15th, the month accrues; before the 15th, it doesn't. |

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

## Phase 8: Payroll (out of scope)

| # | Topic | Decision |
|---|---|---|
| P1 | Scope | **Not in v1.** Decided after Phase 7, in its own question round with HR/finance. Phase 1 already hides financial fields; Phase 3 records lateness and overtime for later use. |
| P2 | Final (2026-11-20) | **Out of scope.** The requirements document doesn't include payroll; v1 = Phases 0–7. Lateness, absence and overtime stay recorded, so a payroll system could use them later. |
