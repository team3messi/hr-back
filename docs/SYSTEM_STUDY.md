# System Study: HR Management System

> Source: the company's functional requirements document (Arabic, 6 pages): *"تصور متطلبات النظام الإلكتروني للإدارة
> والموارد البشرية"*. This study translates and structures it for implementation. Where the source marks an item as a
> **proposed operating procedure** (إجراء تشغيلي مقترح), it is the v1 default and must stay editable from the admin panel.

## 1. Purpose

A unified internal portal that:

- lets every **employee** follow their own file and requests;
- lets **department managers**, **administration/HR** and **executive management** handle approvals and reports;
- links **attendance to the fingerprint device**;
- enforces **permissions and privacy**, especially for complaints.

**Organization today:** about 40 employees in 2 departments, expected to grow.

---

## 2. Roles

Hierarchy (owner decision V1, 2026-11-21): **CEO → Deputy CEO → Administration & HR → department head (automatic) →
employee**, plus the technical **system administrator** and the optional **storekeeper**.

| Role | Arabic | Main permissions |
|---|---|---|
| **Employee** | الموظف | Own file, contract and documents; own attendance, leave and hourly leave; requests, memos and complaints. |
| **Department head** (automatic, not a role) | مدير القسم | Employees of **own department subtree only**, never financial data; first-level approvals; department circulars; monthly evaluations and the monthly report; recommends warnings. |
| **Administration & HR** (`hr`) | الإدارة والموارد البشرية | Files, contracts, balances, requests, memos, reports, the store and stock, settings; final approvals within their authority; handles normal (after the department head) and confidential complaints; proposes warnings and renewals; drafts thank-you letters. |
| **CEO** | المدير التنفيذي | Issues thank-you letters; handles **very confidential** complaints (and those against the Deputy CEO); grants the protected roles; decides cases about the Deputy CEO. |
| **Deputy CEO** | معاون المدير التنفيذي | Final decision on warnings and contract renewals; handles complaints **against the CEO**; monthly complaint counts (no names) and the complaint access-log oversight (metadata, masked); evaluation consistency report; approves thank-you letters to the CEO; decides cases about the CEO. |
| **System administrator** | مسؤول النظام | Operates the system: devices, settings, ordinary permissions, reads the audit log with private values hidden; never complaint content. |
| **Storekeeper** (optional) | أمين المخزن | Catalog, receipts, handovers and custody; granted by HR. |

**Separation rules (Phase 9):** one CEO and one Deputy CEO at a time, never the same person, and never together with
HR; nobody decides, approves or administers their own case or account; a vacant seat leaves its cases pending.

**PDF vs owner decisions:**
- The PDF names the **company owner** for complaints against the CEO and an **auditor / assistant director** for
  counts. Neither is a system role: the owner decided (V2, V4) that both duties belong to the **Deputy CEO**.
- The PDF's single "الإدارة والموارد البشرية" role replaces the earlier split into Administration and HR (V1).
- Warnings and renewals: the PDF says Administration decides; the owner split it: HR proposes, the Deputy CEO decides
  (V3), and the decider is never the subject (V18).
- Open business decisions are listed in `SECURITY_AUDIT.md` (e.g. refusing a complaint naming both executives; the
  Deputy CEO deciding cases about the CEO).

**Visibility rules:** unchanged (a department head sees only their own subtree and never financial data; their own
file and financial records only to the authorized roles).

---

## 3. Employee file

Each employee file contains:

1. Personal data, department, job title, start date; employment contract and all job documents.
2. Attendance log from the fingerprint device, with lateness, absence and working hours per company settings.
3. Leave and hourly-leave log (زمنيات), with used and remaining balance and the status of each request.
4. Log of memos, complaints and requests, including rejected, completed and pending ones, with decisions, notes and dates.
5. Evaluations, thank-you letters, warnings and other recorded employment actions.

**Department manager's file** = a full employee file **plus** an administrative-tasks log: evaluations of their staff,
monthly reports, approvals and decisions on requests, circulars, and the department custody inventory.

---

## 4. Work-time settings

- Working days, working hours, **weekend days** and **official holidays** are set from the admin panel.
- They drive attendance calculation, **deadlines** (counted in working days) and reminders.
- **Defaults:** timezone `Asia/Baghdad`; weekend = **Friday only**. Both are fully configurable.
- The actual fingerprint integration depends on the device's capabilities and data-exchange method (open question C2).

---

## 5. Requests and approval workflow

### 5.1 Employee requests
- Submitted from the employee's account → **Department Manager** (approve/reject with a note) → **Administration**
  (complete the action or give final approval).
- **Request types:** leave, hourly leave, an item from the store (e.g. mouse, cable), fingerprint correction,
  administrative need.
- An employee can **report a fault or damage** to equipment or material; the report is tracked.
- **Statuses visible to the employee:** awaiting department head, awaiting administration, approved, rejected, completed.

### 5.2 Department manager's own requests
- Go to **their own superior**; a manager can never approve their own request.

### 5.3 Delegation and remote action
- A manager can follow and decide on their team's requests through the system even when out of the office.
- **Delegation** is optional and is **always logged** when used.

### 5.4 Configurable chain
- Today there is no level below department manager. The approval chain must be **editable from the admin panel
  without code changes** (e.g. adding a section head or unit level later).

### 5.5 Manager tools (v1)
- A **"Pending my action"** inbox, team leave balances and a **department leave calendar**.
- A manager may **submit a request on behalf of an employee**: the actual submitter is recorded and the employee is notified.

---

## 6. Store (inventory) and issuing materials

- Store, stock balances and stock movements are under **Administration**.
- Item request path: Employee → Department Manager → Administration.
- The storekeeper (or the employee designated by Administration) records the **actual handover**.
- **Stock is deducted only when delivery is confirmed**, never on submission or approval. The record holds
  item, quantity, recipient, date and request number.

> **Settled in Phase 4** ([plan](archive/PHASE_4_PLAN.md)):
> - A `storekeeper` role (granted by Administration) records handovers.
> - Shared (department) requests may be filed only by the department's manager or its follow-up person.
> - Administration may lower, never raise, requested quantities. Partial handovers are allowed. Direct handovers
>   without a request need a reason.
> - Employees see availability, never quantities.
> - Low-stock alerts go to the storekeeper and Administration.

---

## 7. Electronic memos (المطالعات)

- Submitted electronically with a type: **leave** or **problem**; handled by Administration.
- A **leave memo becomes a leave request**; a **problem memo becomes a tracked issue report**.
- A department manager receives their staff's memos according to the memo routing.

> **Settled in Phase 7** (G6, [plan](archive/PHASE_7_PLAN.md)):
> - Memos follow the approval engine (manager → Administration); on-behalf submission is allowed.
> - A leave memo becomes an **approved** leave at final approval: balance and overlap rules apply, and a failure
>   blocks the approval.
> - A problem memo becomes an issue (open → in progress → resolved / closed) handled by Administration, visible to the
>   reporter and their managers.

---

## 8. Circulars (التعاميم)

- A department manager sends circulars **to their own department only**.
- Administration circulars addressed to department heads require **electronic acknowledgment of receipt**.

> **Settled in Phase 7** (G5):
> - The manager's "own department" includes its sub-departments.
> - Administration may also address all employees or chosen departments, with optional acknowledgment.
> - Recipients are frozen at publishing.
> - Reminders every 2 working days while an acknowledgment is pending.
> - No editing: withdraw with a reason (recipients notified).

---

## 9. Department manager duties

- No management level below the department manager today (chain configurable, see 5.4).
- Sees only their department's files, **no financial data**.
- First-level approval of requests before Administration.
- **Not involved in contract renewal.**
- **Shared custody:** recorded under the department; the manager follows periodic inventory counts. Personal
  responsibility is established only by a **signed handover record** in the receiving employee's name. Shared custody
  is **not** automatically charged to the manager.

---

## 10. Monthly employee evaluation

- At the start of each month the system opens a **monthly form for every employee** in the department.
- The department head evaluates on **five criteria, without percentages**:
  1. Attendance commitment
  2. Quality of work
  3. Task completion
  4. Cooperation and communication
  5. Responsibility and initiative
- The form shows the employee's **attendance and lateness for the month** next to it.
- After submission, the employee **views and acknowledges** it, and may add a **written comment or objection**,
  which is saved with the evaluation.
- Stored in the employee file; visible **only** to the employee, their manager, and Administration/HR.
- **Consistency report:** completion rate of evaluations, and managers who give **the same grade to all employees**,
  to detect evaluations becoming a formality.
- **Annual evaluation (v1):** no separate annual form; an **automatic year-end summary** of the monthly evaluations.

> **Settled in Phase 6** (M2–M6, [plan](archive/PHASE_6_PLAN.md)):
> - Who gets a form: active on the month's last day and hired by the 15th.
> - Who evaluates: no manager → the next one up; a manager → the parent manager; a top-level manager →
>   Administration.
> - Forms may be excluded (e.g. a full-month leave) with a reason.
> - Administration may reopen a form until the employee acknowledges it.
> - The comment window is 5 working days; an objection notifies HR, which may respond. Grades never change
>   automatically.
> - Consistency flag: all of a manager's evaluations in a month (3+ employees) identical on every criterion.
> - The year-end summary averages each criterion (rounded half up) and is frozen after December.
> - The CEO has no access.


## 11. Monthly department report

- The system **auto-compiles** department data; the manager adds notes and submits it to Administration.
- **Contents:** attendance, lateness and absence; leave; pending requests; completed evaluations; department custody;
  circular acknowledgments.

> **Settled in Phase 6** (M7): the report covers the manager's direct staff. The manager can refresh it until
> submitting; a parent manager sees the reports of sub-departments.


## 12. Evaluation and report schedule

| When | System action |
|---|---|
| **Last working day of the month**, 10:00 during working hours | **One combined** alert to each department manager about the evaluation and the report, with the number of remaining evaluations and a direct link to the form. |
| **1st day of the next month** | The monthly cycle opens: evaluation forms are ready and the compiled report is generated from system data. |
| **Working days 1–3** | Deadline for submitting evaluations and report. **Daily reminder** while either is incomplete. |
| **Day 4** | **Automatic escalation** to Administration listing late departments; the department is flagged **"Late"** in the audit report. |

**Completion rules:**
- A department counts as complete only when **both** the evaluations and the report are submitted.
- The deadline is **3 working days**; weekends and official holidays are **not** counted. The duration is configurable.

**Notification channels:** in-app, email, and phone notification (app/browser push in v1; SMS once a provider exists).
The end-of-month message combines evaluation + report into **one** notification. Reminders repeat while work is
outstanding, then escalate on day 4.

> **Settled in Phase 6** (M8–M10): one escalation on day 4; the Late flag stays even if submitted later; the deadline
> and alert time are settings; push = Web Push (browser / PWA).

---

## 13. Complaints and privacy

### 13.1 Levels

The employee chooses a level and the person or party complained against. The system routes automatically by level
and by the identity of the accused. The employee may **raise** the level but **cannot lower** it below what the
accused's identity requires.

| Level | When used | Handler and visibility |
|---|---|---|
| **Normal** (عادية) | General complaint or against a colleague | Department Manager, then Administration. **Does not reach the CEO** and does not appear in the CEO's notifications, reports, or even counts. |
| **Confidential** (سرية) | Chosen by the employee, or **forced** when the **department manager** is the accused | Goes **directly to Administration & HR**, bypassing the department manager. The manager and the department never see it in any notification, dashboard, counter or report, and only learn of it after closure by Administration's decision. |
| **Very confidential** (سرية جداً) | Chosen by the employee for any complaint, or **forced** when the accused is in **Administration or HR** | Goes to the **CEO alone**, who handles it. Never passes through or is visible to Administration or HR. |

### 13.2 Additional controls

1. Accused is Administration, HR or any of their staff → forced to **very confidential**.
2. Accused is the department manager → forced to **confidential**, sent directly to Administration & HR; the manager
   is not informed before or after closure except by Administration's decision. The employee cannot lower the level.
3. Escalation of overdue **normal** and **confidential** complaints stays inside administration (to the Administration
   & HR director or whoever Administration designates). It **never** escalates to the CEO.
4. The CEO's office cannot see very confidential complaints except through a **recorded delegation**. If the
   assistant director is the accused, they cannot see the complaint.
5. The **auditor** sees a monthly report of **counts only** (confidential and overdue complaints), with no names or details,
   and is excluded when they are party to a complaint.
6. The **system administrator** cannot see confidential complaint content.
7. **Every authorized access is logged.** Confidential complaints **can never be deleted** and are kept with an audit trail.
8. A complaint **against the CEO** goes directly to the **company owner**, outside the admin/HR path. If a board is
   formed, the owner/board sets an independent channel, and access and action rights are recorded in the system.

> **Implementation note:** this is the highest-risk area of the system. Visibility rules are enforced by Policies and
> query scopes, and covered by feature tests for every role × level × accused combination.

> **Settled in Phase 5** ([plan](archive/PHASE_5_PLAN.md)):
> - Four levels (adds the owner channel for complaints against the CEO); 1–5 accused, the strictest level wins.
> - Normal complaints go to the complainant's manager first, Admin & HR only after forwarding or escalation.
> - Overdue = 10 working days.
> - An accused person never sees the complaint anywhere.
> - Content is encrypted; there is a separate access log, and complaints are excluded from the general audit log.
> - The auditor's counts show "<3" for 1–2.
> - Outcome disclosure to the accused only after closing, by the handler's choice.

---

## 14. Contracts

- The system alerts HR and Administration **30 days before a contract expires**.
- HR prepares the contract; Administration approves it. **The department manager is not part of renewal.**
- On the 30-day alert: HR submits the contract status and its recommendation → Administration decides renew / not renew
  **within 5 working days** → HR informs the employee immediately after the decision, within the notice period required
  by the contract and applicable law.

> **Settled in Phase 7** (G2):
> - The alert covers every contract with an end date (one alert at 30 days).
> - HR is reminded after 2 working days; Administration daily once the 5-working-day decision is late.
> - "Renew" doesn't create the new contract automatically (HR records it and links it); "not renew" doesn't
>   terminate.
> - Optional numbered renewal / non-renewal letter archived into the file.
> - Nobody acts on their own renewal case.


## 15. Thank-you letters

- Issued **only by the CEO in coordination with Administration**. A department manager can neither propose nor issue one.
- The employee receives a notification and **acknowledges receipt**; the letter is stored in their file and record.

> **Settled in Phase 7** (G3): drafted by Administration or the CEO, issued on the CEO's approval (numbered TL-); the
> manager sees only that a letter was issued.


## 16. Warnings

1. The department manager submits a **documented recommendation**: incident date, description, available documents.
2. HR records the incident and notifies the employee, who has **3 working days to respond**.
3. HR reviews the facts and the response and proposes an action.
4. Administration **approves or rejects** the decision.
5. HR informs the employee and stores the decision and response in the file.

A warning is **never** issued on the department manager's proposal alone.

> **Settled in Phase 7** (G4):
> - HR may also start a case itself.
> - Levels: note (لفت نظر) / warning / final warning.
> - The response may include a file.
> - The manager sees status + final level only; the archived warning is hidden from managers.
> - No expiry in v1.


## 17. Custody (العهد)

- **Personal custody:** recorded in the employee's name.
- **Shared custody:** recorded in the department's name; the manager appoints a follow-up person for inventory counts,
  which follow a periodic schedule set by Administration.
- Every individual handover is confirmed by a **handover record** in the recipient's name.
- Shared custody is **not** a personal financial liability of the department manager unless they received it in their
  own name with a separate record.

> **Settled in Phase 4** (K2, K3, K7–K9):
> - Personal responsibility starts when the recipient acknowledges the handover in the app.
> - Damaged returns are decided by Administration; lost items are written off with a reason; no financial charge in
>   v1.
> - Counts: the follow-up person counts within 3 working days; Administration reviews.
> - Transfers need a new handover record.
> - Termination with open custody is a warning, not a block.

§20: no change.

---

## 18. Admin panel settings

Configurable without code changes:

- Permissions and roles
- Organizational hierarchy and approval chains
- Working days, working hours, weekend days, official holidays
- Reminder and escalation timing (e.g. the 3-working-day deadline)
- Request types
- Form templates
- Evaluation criteria

The defaults above configure v1; all remain editable from the panel.

---

## 19. Cross-cutting requirements

| Requirement | Source |
|---|---|
| Audit log of approvals, delegations, confidential access and settings changes | §2, §5.3, §13 |
| Working-day arithmetic (deadlines exclude weekends and official holidays) | §4, §12, §14, §16 |
| Notifications: in-app, email, push; SMS later | §12 |
| Strict data scoping by role and department; financial data hidden from managers | §2, §9 |
| No deletion of complaints; soft deletes elsewhere | §13 |

## 20. Out of scope / not yet specified

- **Payroll** is **out of scope** (owner decision, 2026-11-20): the requirements document doesn't include it. Its only
  financial rules (managers never see financial data; shared custody is not a manager's personal liability) are built.
- Fingerprint device integration details (open question C2).
- Leave types, entitlements and accrual rules (open question C3).
