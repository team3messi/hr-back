# System Study: HR Management System

> Source: the company's functional requirements document (Arabic, 6 pages): *"تصور متطلبات النظام الإلكتروني للإدارة
> والموارد البشرية"*. This study translates and structures it. Each section states the rule the system follows today;
> where a later business decision changed or completed the source, the decision id is given in brackets and explained
> in [`DECISIONS.md`](DECISIONS.md). Items the source marks as a **proposed operating procedure** (إجراء تشغيلي مقترح)
> are defaults that stay editable from the settings.

## 1. Purpose

A unified internal portal that:

- lets every **employee** follow their own file and requests;
- lets **department heads**, **HR** and **executive management** handle approvals and reports;
- links **attendance to the fingerprint device**;
- enforces **permissions and privacy**, especially for complaints.

**Organization today:** about 40 employees in 2 departments, expected to grow; departments may nest to any depth.

The system works in Arabic and English: the interface and API answer in the user's language, emails and notifications
follow each user's saved language, and printed documents (PDF, Word) are always Arabic (V28). Every status, type or
level the system shows has a plain phrase in both languages, never a code (V32).

---

## 2. Roles

Hierarchy: **CEO → Deputy CEO → HR → department head (automatic) → employee**, plus the technical **system
administrator** and the optional **storekeeper** (V1, V5). Administration is part of HR. The source document's
**company owner** and **auditor / assistant director** are not roles in the system: their duties belong to the Deputy
CEO (V1, V4; complaints against the CEO: see §13).

| Role | Arabic | Main permissions |
|---|---|---|
| **Employee** | الموظف | Own file, contract and documents; own attendance, leave and hourly leave; requests, memos and complaints. |
| **Department head** (automatic, not a role) | مدير القسم | Employees of their **own department and its sub-departments** (S4), never financial data; first-level approvals; department circulars; monthly evaluations and the monthly report; recommends warnings. |
| **HR** (`hr`, Administration & HR) | الإدارة والموارد البشرية | Files, contracts, balances, requests, memos, reports, the store and stock, settings; the HR approval step of every request (V29); handles normal (after the department head) and confidential complaints; proposes warnings and renewals; drafts thank-you letters. |
| **CEO** | المدير التنفيذي | Issues thank-you letters (V10); handles **very confidential** complaints and complaints against the Deputy CEO (V17); grants the protected roles (V6); decides cases about the Deputy CEO (V18). |
| **Deputy CEO** | معاون المدير التنفيذي | Decides warnings and contract renewals (V3); monthly complaint counts without names and the complaint access-log oversight, masked (V4, V15); evaluation monitoring and consistency report (V4); approves thank-you letters addressed to the CEO (V10); decides cases about the CEO (V18); the fallback approver for an HR member's own request when no other HR member is available (V29). |
| **System administrator** | مسؤول النظام | Operates the system: devices, settings, ordinary permissions (V8); reads the audit log with personal and financial values hidden (V11); never sees complaints. |
| **Storekeeper** (optional) | أمين المخزن | Catalog, stock-in, handovers, returns, transfers and custody; granted and removed by HR (V5, K11). |

**Separation rules:**
- One active CEO and one active Deputy CEO at a time, never the same person (V20); a vacant seat leaves its cases
  waiting (V20a).
- Nobody decides, approves or administers their own case, record or account (H-04, V18, WF-D3); an HR member's record
  is handled by another HR member.
- The CEO, Deputy CEO, HR and system-administrator roles are granted only by the CEO, never to oneself (V6). Every
  change to a sensitive role, account or permission notifies the CEO and the Deputy CEO (V9).

**Visibility rules:** a department head sees only their own subtree and never financial data; financial data is
visible to HR only, and an employee always sees their own (S5, S15, F6).

---

## 3. Employee file

Each employee file contains:

1. Personal data, department, job title, start date; employment contract and all job documents.
2. Attendance log from the fingerprint device, with lateness, absence and working hours per company settings.
3. Leave and hourly-leave log (زمنيات), with the balance (entitled, carried over, used, pending, remaining) and the
   status of each request.
4. Log of memos and requests, including rejected, completed and pending ones, with decisions, notes and dates.
   Complaints are never shown on the employee file (F8).
5. Evaluations, thank-you letters, warnings and other recorded employment actions.

**Department head's file** = a full employee file **plus** an administrative-tasks log: evaluations of their staff,
monthly reports, approvals and decisions on requests, circulars, and the department custody inventory.

**Go-live data:** HR imports existing employees, opening leave balances and current contracts from downloadable Excel
templates; each import is previewed with row errors, then confirmed all-or-nothing (V35).

---

## 4. Work-time settings

- Working days, working hours, **weekend days** and **official holidays** are set in the settings.
- They drive attendance calculation, **deadlines** (counted in working days) and reminders.
- **Defaults:** timezone `Asia/Baghdad`; weekend = **Friday only**; company schedule Saturday–Thursday 08:00–16:00.
  An employee's schedule overrides the department's, which overrides the company's; date-range overrides are possible
  (P1-Q).
- **Fingerprint device:** ZKTeco, sending punches to the system over the network, with file import as a fallback
  (CQ-C2, A1–A3).
- **Attendance rules:** a 10-minute grace period; no punch = absent; one punch = incomplete; first punch in, last punch
  out (A4). Absence is marked and notified, nothing is deducted (AT-T2); lateness above 60 minutes in a month triggers
  a warning to the head and HR (AT-T3); overtime is recorded only (A6).

---

## 5. Requests and approval workflow

### 5.1 Employee requests
- **Approval path (V29):** an employee's request goes to their **department head**, then **HR**. The CEO and the Deputy
  CEO are never in these paths.
- **Request types:** leave (including hourly leave), an item from the store (e.g. mouse, cable), fingerprint
  correction, administrative need, memo, and a **fault or damage report** on equipment or material, which is tracked
  (LV-R21, V14).
- **Statuses visible to the employee:** awaiting department head, awaiting HR, approved, rejected, completed. A
  rejection needs a reason (WF-D2).

### 5.2 Department head's own requests
- A department head's own request, or a request from a department without a head, goes **straight to HR** (V29).
- An HR member's own request goes to **another HR member**; only when no other HR member is available does the Deputy
  CEO decide (V29). Nobody approves their own request (WF-D3).

### 5.3 Delegation and remote action
- A head can follow and decide on their team's requests through the system even when out of the office; a head on
  leave keeps their approvals (V12).
- **Delegation:** a head may hand their approvals to one person for a date range; decisions record that they were taken
  on the head's behalf (LV-R18).

### 5.4 Configurable chain
- Today there is no level below department head. Approval chains are **edited by HR without code changes**; changes
  apply to new requests only (WF-D1). A chain cannot include a CEO or Deputy CEO step (V29).

### 5.5 Manager tools
- A **"Pending my action"** inbox, team leave balances and a **department leave calendar** (WF-D4, E8).
- A head may **submit a request on behalf of an employee**: the actual submitter is recorded and the employee is
  notified.

---

## 6. Store (inventory) and issuing materials

- Store, stock balances and stock movements are under **HR**; the optional storekeeper runs them day to day (K11).
- Item request path: employee → department head → HR (K1, V29). A department (shared) request may be filed only by the
  department's head or its custody follower.
- The storekeeper records the **actual handover**; the recipient acknowledges receipt in the app (K2).
- **Stock is deducted only at handover**, never on submission or approval, and never below zero (ST1–ST4, K6). The
  record holds item, quantity, recipient, date and request number.
- The final approver may lower, never raise, requested quantities; partial handovers are allowed; a direct handover
  without a request is allowed with a reason (K5).
- Employees see availability ("available / out of stock"), never quantities (K4). Low-stock alerts go to the
  storekeeper and HR (K6).
- Existing stock and custody can be imported from the store workbook (SI-D1–SI-D9).

---

## 7. Electronic memos (المطالعات)

- Submitted electronically with a type: **leave** or **problem**; they follow the approval path of §5 (G6, V29), and a
  head may submit one on behalf of their staff.
- A **leave memo becomes an approved leave** at final approval: balance and overlap rules apply, and a failure blocks
  the approval.
- A **problem memo becomes a tracked issue** (open → in progress → resolved / closed), handled by HR and visible to the
  reporter and their heads.

---

## 8. Circulars (التعاميم)

- A department head sends circulars **to their own department** (including its sub-departments).
- HR circulars may address department heads, chosen departments or all employees, with optional **electronic
  acknowledgment of receipt**.
- Recipients are fixed at publishing; reminders every 2 working days while an acknowledgment is pending; no editing
  after publishing (withdrawal with a reason) (G5).

---

## 9. Department head duties

- No management level below the department head today (chain configurable, see 5.4).
- Sees only their department's files, **no financial data**.
- First-level approval of requests before HR.
- **Not involved in contract renewal.**
- **Shared custody:** recorded under the department; the head (or the custody follower they appoint) follows periodic
  inventory counts. Personal responsibility is established only by a **signed handover record** in the receiving
  employee's name. Shared custody is **not** automatically charged to the head.

---

## 10. Monthly employee evaluation

- At the start of each month the system opens a **monthly form** for every employee active on the month's last day and
  hired by the 15th (M2). The CEO and the Deputy CEO receive no form (M11).
- The department head evaluates their direct staff on **five criteria, on a word scale without percentages** (EV1, M4):
  1. Attendance commitment
  2. Quality of work
  3. Task completion
  4. Cooperation and communication
  5. Responsibility and initiative
- Who evaluates when there is no direct head: the next head up (M2). Forms may be excluded (e.g. a full-month leave)
  with a reason.
- The form shows the employee's **attendance and lateness for the month** next to it.
- After submission the form is locked; the employee **views and acknowledges** it and may add a **written comment or
  objection** within 5 working days. An objection notifies HR, which may respond; grades never change automatically.
  HR may reopen a form with a reason until the employee acknowledges it (M3, EV2).
- Stored in the employee file; visible **only** to the employee, their head and HR.
- **Monitoring (Deputy CEO, V4):** completion rate, heads who give **identical grades to all their employees** (3 or
  more employees, every criterion), and the grade spread (M5).
- **Annual evaluation:** no separate annual form; an **automatic year-end summary** of the monthly evaluations, frozen
  after December (M6).

---

## 11. Monthly department report

- The system **auto-compiles** the department's data for the head's direct staff; the head adds notes until submitting
  it to HR (M7). A parent head sees the reports of sub-departments.
- **Contents:** attendance, lateness and absence; leave; pending requests; completed evaluations; department custody;
  circular acknowledgments.

---

## 12. Evaluation and report schedule

| When | System action |
|---|---|
| **Last working day of the month**, 10:00 | **One combined** alert to each department head about the evaluation and the report, with the number of remaining evaluations and a direct link to the form. |
| **1st day of the next month** | The monthly cycle opens: evaluation forms are ready and the compiled report is generated. |
| **Working days 1–3** | Deadline for submitting evaluations and the report. **Daily reminder** while either is incomplete. |
| **Working day 4** | **One escalation** to HR listing late departments; the department is flagged **"Late"**, and the flag stays even after a late submission (M1, M8). |

**Completion rules:**
- A department counts as complete only when **both** the evaluations and the report are submitted.
- The deadline is **3 working days**; weekends and official holidays are **not** counted. The deadline and the alert
  time are settings (M9).

**Notification channels:** in the app, by email, and as browser / installed-app push notifications (LV-R20, M10); SMS
once a provider exists. Each user receives them in their saved language (V28).

---

## 13. Complaints and privacy

### 13.1 Levels

The employee names 1 to 5 accused people or departments and chooses a level. The system routes automatically by level
and by the identity of the accused; the strictest level required by any accused applies. The employee may **raise**
the level but **cannot lower** it below what the accused's identity requires. Complaints are never anonymous and never
filed on someone else's behalf (CP1).

| Level | When used | Handler and visibility |
|---|---|---|
| **Normal** (عادية) | General complaint or against a colleague | Department head first, then HR after forwarding or escalation. **Never reaches the CEO**, not even in counts. |
| **Confidential** (سرية) | Chosen by the employee, or **forced** when the **department head** is the accused | Goes **directly to HR**, bypassing the head. The head and the department never see it anywhere, and learn the outcome only if the handler discloses it after closing. |
| **Very confidential** (سرية جداً) | Chosen by the employee, or **forced** when the accused is in **HR** | Goes to the **CEO alone**. Never visible to HR. |

### 13.2 Additional rules

1. Accused in HR → forced to **very confidential**.
2. Accused is the department head → forced to **confidential**, sent directly to HR; the employee cannot lower it.
3. **Complaints against the CEO are not accepted** (V30): the CEO cannot be named as the accused, directly or through a
   department the CEO manages directly, and is not offered in the accused list. The CEO's own complaint against HR
   staff goes to the **Deputy CEO alone** (V30).
4. Complaints against the Deputy CEO are handled by the CEO; a complaint naming both the CEO and the Deputy CEO is
   refused (V17).
5. A complaint is **overdue after 10 working days**; escalation stays inside HR and **never** reaches the CEO (CP2).
6. The CEO never sees normal or confidential complaints; HR never sees very confidential ones; the system administrator
   sees none; an accused person never sees the complaint anywhere (CM-A10–CM-A27).
7. The **Deputy CEO** sees a monthly report of **counts only** (values 1–2 shown as "<3"), excluding complaints they are
   party to, and oversees the **access log** with metadata only (V4, V15, V16).
8. **Every authorized access is logged.** Complaint content is encrypted; complaints **can never be deleted**; a closed
   complaint is never reopened, though a new one may reference it (CP3).
9. The outcome may be disclosed to the accused (or their head) only after closing, by the handler's choice.

> **Note:** this is the highest-risk area of the system. Visibility rules are enforced on every screen, list, count and
> notification, and are covered by automated tests for every role, level and accused combination.

---

## 14. Contracts

- A renewal case opens **30 days before a contract ends** (every contract with an end date) and HR is alerted (G2).
- HR submits the contract status and its recommendation → the **Deputy CEO** decides renew / not renew **within 5
  working days** (V3) → HR informs the employee and records it within 2 working days of the decision (V13).
  **The department head is not part of renewal.**
- Reminders: HR after 2 working days; the Deputy CEO daily once the decision is late.
- "Renew" does not create the new contract automatically (HR records it); "not renew" does not terminate.
- An optional numbered renewal / non-renewal letter is archived into the file. Nobody acts on their own renewal case
  (V18).

---

## 15. Thank-you letters

- Drafted by HR or the CEO and **issued on the CEO's approval** (numbered `TL-`); a letter addressed to the CEO is
  approved by the Deputy CEO (G3, V10). A department head can neither propose nor issue one and sees only that a letter
  was issued.
- The employee receives a notification and **acknowledges receipt**; the letter is stored in their file (G1).

---

## 16. Warnings

1. The department head submits a **documented recommendation** (incident date, description, documents), or HR starts
   the case itself (G4).
2. HR records the incident and notifies the employee, who has **3 working days to respond** (with an optional file).
3. HR reviews the facts and the response and proposes an action: note (لفت نظر), warning or final warning (L2).
4. The **Deputy CEO** approves or rejects the decision (V3); the decider is never the subject (V18).
5. HR informs the employee and stores the decision and response in the file (numbered `WR-`).

A warning is **never** issued on the department head's proposal alone. The head sees the status and final level only.

---

## 17. Custody (العهد)

- **Personal custody:** recorded in the employee's name; personal responsibility starts when the recipient
  acknowledges the handover (K2).
- **Department custody:** the contents of the department's rooms (RM-R1–RM-R11); the head appoints one custody follower
  (otherwise the head) for inventory counts, which follow a schedule set by HR (K7, RM-R7).
- Counts follow the company's paper form, are signed electronically within 3 working days and reviewed by HR (K7,
  RM-R6).
- Every individual handover is confirmed by a **handover record** in the recipient's name; transfers need a new
  acknowledged handover (K8).
- Damaged returns are decided by HR (repair or write-off); lost items are written off with a reason; **no financial
  charge** (K3).
- Shared custody is **not** a personal financial liability of the department head unless they received it in their own
  name with a separate record. Termination with open custody is a warning, not a block (K9).

---

## 18. Settings

Configurable without code changes:

- Permissions (ordinary permissions by the system administrator; sensitive ones by the CEO, V8)
- Organizational hierarchy and approval chains (WF-D1)
- Working days, working hours, weekend days, official holidays
- Reminder and escalation timing (e.g. the 3-working-day deadline)
- Letter templates (G1)
- Evaluation criteria (changes apply to future months, M4)

The six request types themselves are fixed; their timings are settings (V14).

---

## 19. Cross-cutting requirements

| Requirement | Source |
|---|---|
| Audit log of approvals, delegations, confidential access and settings changes; personal and financial values shown to HR only (V11) | §2, §5.3, §13 |
| Working-day arithmetic (deadlines exclude weekends and official holidays) | §4, §12, §14, §16 |
| Notifications in the app, by email and as push; SMS later; each in the user's language (V28) | §12 |
| Strict data scoping by role and department; financial data hidden from heads | §2, §9 |
| No deletion of complaints; leavers' data is kept | §13 |
| Files downloaded through short-lived signed links (S17) | §3 |
| Exports: lists as Excel built from the same scoped data the screen shows (V31); official documents (PDF, Word) generated by the system, always in Arabic (V28) | — |

## 20. Additions beyond the source document

Built on the same rules (scoping, approvals, audit), each detailed in [`DECISIONS.md`](DECISIONS.md):

- **Clearance** at termination: a checklist of open items and a clearance certificate (CLR-C1–CLR-C9).
- **Correspondence register**: incoming and outgoing letters, assignment and due dates (CO1–CO7).
- **Recruitment**: candidates, interview notes and conversion to an employee (REC-R1–REC-R9).
- **Training records** with certificates verified by HR (TR-T1–TR-T8).
- **Rooms** for department custody (RM-R1–RM-R11).
- **Dashboard** per account type (DASH-D1–DASH-D6).
- **Go-live imports**: store workbook and HR data (SI-D1–SI-D9, V35).

## 21. Out of scope

- **Payroll** (PAY-2): lateness, absence and overtime are recorded for reference only.
- **Onboarding** and **re-hire** (S13).
- **Dashboard trends**: planned after go-live (W-9b).
