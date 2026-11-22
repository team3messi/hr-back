# Phase 6 Plan: Monthly Evaluations, Department Reports, Reminders and Escalation

**Status:** ✅ Built and cross-reviewed (2026-11-20).
**Sources:** the Arabic PDF + `SYSTEM_STUDY.md` §10–12, §18 + EV1–EV3. **Design:** worker 2. **Team:** slave1 + slave2.

## 1. Decisions (project owner, 2026-11-20)

| # | Topic | Decision |
|---|---|---|
| M1 | Timing | Month M is evaluated with forms created on the **1st of M+1** (attendance complete). Last working day of M at 10:00: **one combined** alert per manager (evaluations + report, counts, link). Deadline: working days 1–3 of M+1, daily reminders; day 4: one escalation to Administration + **"Late"** flag. A department is complete only when **both** the evaluations and the report are submitted. |
| M2 | Who / by whom | A form for every employee active on the month's last day and hired by the 15th; not those terminated during the month. Full-month leave still gets a form; the manager may **exclude** it with a reason. The department manager evaluates direct staff (no manager → the next manager up); a manager is evaluated by the parent department's manager, a top-level manager by Administration. Administration may reassign an absent evaluator's forms (audited). Someone who moved during the month is evaluated by the department they're in on the last day. |
| M3 | After submission | Locked; Administration can **reopen** with a reason (audited) until the employee acknowledges. The employee views and **acknowledges** (one reminder after 2 working days; never automatic) and may add a **comment or objection** within 5 working days. Objection → HR notified; HR writes a response visible to the employee, the manager and Admin/HR; grades never change automatically. Visibility: the employee, their manager(s) and Admin/HR only. |
| M4 | Grades and criteria | 5 criteria, word scale 5 = excellent … 1 = weak (EV1). Criteria editable; changes apply to **future** months only (snapshot per cycle). |
| M5 | Consistency report | Completion rate per department/manager; a manager is flagged when all their evaluations in a month (3+ employees) are identical on every criterion; grade spread per manager over the year. Admin/HR/auditor. |
| M6 | Year-end summary | Automatic, no annual form: average per criterion over evaluated months, shown as word + number; frozen after the December cycle. |
| M7 | Department report | Auto-compiled for the manager's direct staff: attendance (present/absent/late/early/overtime), leave by type, pending requests (count, oldest), evaluations x/y, department custody (open items, last count), circular acknowledgments (Phase 7 hook). The manager adds notes, can refresh until submitting; a parent manager sees sub-departments' reports. |
| M8 | Late flag | Stays even if submitted later (shown in the review report); one escalation on day 4; daily reminders continue until complete. |
| M9 | Settings | Deadline (3 working days) and the alert time (10:00) editable. |
| M10 | Push | **Web Push** to browsers / installed PWA now (package `minishlink/web-push`, VAPID keys in `.env`, a service worker in hr-front); in-app + email unchanged; SMS later. |

## 2. Modules and data

- **Performance:** `evaluation_criteria`, `performance_cycles` (year/month, deadlines, criteria snapshot), `department_cycles` (progress, report submitted, completed, late), `employee_evaluations` (+ attendance snapshot, acknowledgment, comment/objection, HR response), `employee_evaluation_scores`, `annual_evaluation_summaries`.
- **DepartmentReports:** `department_reports` (compiled sections jsonb, notes, status), compiled by one small section provider per data source.
- **Notifications:** `push_subscriptions` + a Web Push channel.
- Jobs: month-end alert (daily 10:00, acts on the last working day), open cycle (1st 00:30), reminders (working days), escalation (day 4), year-end summary. All idempotent.

## 3. Execution

- **Lead (Stage 1):** migrations + ERD, permissions (`evaluations.view_all`, `evaluations.respond`, `performance.manage`, `performance.monitor`, `department_reports.view_all`), settings, criteria seeding, interfaces (`EvaluationProgress`, report section provider), events, skeletons, the package, scheduler entries.
- **slave1 (Performance):** criteria, cycle opening of forms, the evaluation lifecycle + privacy, attendance snapshot, consistency report, year-end summary.
- **slave2 (Reports + schedule + push):** report compilation and providers, notes / submit, department cycles, the 5 jobs, completion rule, Late flag, escalation, Web Push, Phase 6 notifications.
- Cross-review, integration, docs, gate, push.
