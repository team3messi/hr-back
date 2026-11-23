# Phase 11 Plan: New Modules (dashboard, clearance, employment type, onboarding, recruitment, training, correspondence)

**Status:** ✅ **Group 2 built and independently re-verified (2026-11-22).** Group 3 is postponed until after go-live (owner); its open questions are asked before it starts.
**Why a separate phase:** Phase 10 is the contract hr-front is waiting for (flags, salary, feed, exports) and closes
the security audit's Low items; it can ship on its own. The modules here are **new business areas**, each with its own
data, its own permission matrix and its own audit round. Keeping them in a separate phase keeps each audit round small
and lets the frontend start on Phase 10 first. The owner's order is kept: **group 2** (clearance, dashboard, employment
type), then **group 3** (onboarding, recruitment, training, correspondence).
**Process:** as in Phase 10: before each module is built, the independent auditor reviews its permission matrix and writes
the failing `security-spec` tests; workers fix until they pass; the auditor re-verifies and tries to bypass.
**Every module:** Policies for every action; list queries scoped before filters; `abilities` flags on every resource;
nobody acts on their own record; audit logging (free-text and personal values `[hidden]` for the system admin, V11);
complaint data never leaves the complaint module; uploads use the existing rules (content-checked MIME, size limit,
private disk, 5-minute signed links re-checked at download); every list is exportable through the Phase 10 export
framework with the same scope and masking.


## 0. Read first: every conflict and open question (Phases 10 and 11)

Owner decisions of **2026-11-22** are marked **DECIDED**; the rest are **OPEN**, each with the lead's recommendation.
Nothing that depends on an OPEN item is built before it is answered.

### 0.1 Conflicts with existing decisions

| # | Conflict | Decision |
|---|---|---|
| C1 | Clearance reassigns a department head's work after termination, but **P4** blocks terminating a manager until a new manager is appointed. | **DECIDED:** keep P4 (appointing the new manager reroutes the approvals; the clearance only verifies evaluations and the custody follower). |
| C2 | "Add employment type (employee, trainee)", but the field already exists with four values (permanent, fixed_term, part_time, trainee) and a history. | **DECIDED:** keep the four values; add only the filters and groupings. |
| C3 | The Dashboard is in group 2, while F1 (dashboard aggregates) is in the group-1 list. | **DECIDED:** the same feature, built once in group 2. |
| C4 | Confidential correspondence visible to all of HR, even when a letter concerns an HR member. | **DECIDED:** a "concerns" list; those people never see the letter, even if they hold HR. |
| C5 | Exports "salary only for HR" vs F6 (the employee sees their own salary). | **DECIDED:** follow F6; the employee's own rows include their own salary. |
| C6 | Onboarding tasks owned by the new employee vs "nobody acts on their own record". | **DECIDED:** only `employee`-kind tasks (self-acknowledgements). |
| C7 | Training "HR sees all" vs the CEO and Deputy, who see every employee file. | **DECIDED:** the CEO and the Deputy see **everyone's trainings, read-only** (consistent with their view of every employee file); they change nothing. |

### 0.2 Phase 10 questions

| # | Question | Decision / recommendation |
|---|---|---|
| Q1 | Excel library (a new Composer package). | **DECIDED:** OpenSpout (latest stable), `composer audit` after adding it. PDF stays on mPDF. |
| Q2 | HR's own salary when there is no other HR member. | **DECIDED:** as H-04, the CEO or the Deputy may edit it (they still can't read other salaries). |
| Q3 | Currency. | **DECIDED:** IQD only, `numeric(12,2)`, no currency column. |
| Q4 | Small exports synchronous or always queued? | **DECIDED:** always queued. |
| Q5 | Export file lifetime and limits. | **DECIDED:** files kept 24 h; max 50,000 rows; 5 exports per user per 10 min, 2 running at a time. |
| Q6 | Audit-log export. | **DECIDED:** not in the first cut. |

### 0.3 Phase 11 questions

| # | Question | Decision / recommendation |
|---|---|---|
| Q-C1 | Terminating a department head (conflict C1). | **DECIDED:** keep P4. |
| Q-CL2 | Pending requests at termination: cancelled automatically or closed by HR? | **DECIDED (2026-11-22):** the employee's own pending requests of every type are cancelled automatically (reason "end of service") and recorded as done checklist items; **issues already created from a problem memo, and fault reports, stay open** (they concern the company, not the employee). |
| Q-CL3 | A custody record found after the certificate was issued. | **DECIDED:** the certificate stays in the file as history; HR adds the new item, which reopens the clearance; once resolved, a new certificate is issued and marked as superseding the old one; audited. |
| Q-D1 | Dashboard refresh. | **DECIDED:** computed on request, cached up to 60 s, keyed **per user** (never per role), and **cleared immediately** when that user's roles, permissions or managed departments change. The auditor tests both. |
| Q-E1 | Trainees: anything beyond the filter? | **DECIDED:** the filter and grouping only; trainee maternity eligibility stays a go-live item to confirm with HR / legal (I2). |
| Q-O1 | (Onboarding DROPPED 2026-11-23.) Auto-complete onboarding tasks from real events (account created, device handed over)? | **OPEN.** Recommendation: yes for those two; the others manual. |
| Q-O2 | Tasks owned by the new employee (conflict C6). | **DECIDED:** self-acknowledgement tasks only. |
| Q-R1 | Retention of rejected candidates. | **DECIDED:** **6 months** after rejection, then the CV and notes are deleted; an anonymous record is kept. |
| Q-R2 | "Hiring department head": exact department or also heads above? | **OPEN.** Recommendation: that department's head and the heads above it (subtree rule). |
| Q-R3 | May the head move a candidate to "interview"? | **OPEN.** Recommendation: notes yes, stage changes HR only. |
| Q-T1 | May heads enroll their staff in training? | **OPEN.** Recommendation: no, they ask HR. |
| Q-T2 | May employees upload their own certificate? | **OPEN.** Recommendation: yes, as "pending verification"; HR verifies (never its own). |
| Q-T3 | CEO / Deputy see all trainings (conflict C7). | **DECIDED:** yes, read-only (see C7). |
| Q-T4 | Course cost? | **OPEN.** Recommendation: not stored (financial; payroll out of scope). |
| Q-CO1 | Correspondence numbering. | **DECIDED:** `IN-2026-0001` / `OUT-2026-0001`, sequential and gapless per year and direction; the sender's number in `external_reference`. |
| Q-CO2 | Who sees non-confidential correspondence beyond HR and assignees? | **OPEN.** Recommendation: the CEO and the Deputy. |
| Q-CO3 | Who registers correspondence? | **OPEN.** Recommendation: HR only. |
| Q-C2 | A confidential letter about a person (conflict C4). | **DECIDED:** the "concerns" list. |


### 0.5 Group 3 decisions (owner, 2026-11-23)

**Onboarding is DROPPED** (HR handles new hires with the existing screens). Order: rooms (`ROOMS_PLAN.md`) first, then
correspondence, recruitment, training; the auditor's tests first for each. Tiers: training **light**; recruitment and
correspondence **full**. Where this list differs from §5–§8 below, this list wins.

| # | Topic | Decision |
|---|---|---|
| T1 | Training model | No course catalog: one **training record** per training (course name, provider, start / end date, hours, certificate, status under review / approved / rejected, reject reason). The **employee submits their own**; HR verifies, approves or rejects with a reason; HR may also add one directly. |
| T2 | Certificate | PDF / JPG / PNG ≤ 10 MB, private, signed links; on approval it becomes an employee document of a new type "training certificate". |
| T3 | Rejected | Not editable; the employee submits a new one (the rejected one stays as history); a submission under review may be withdrawn. |
| T4 | Who decides | HR; an HR member's own submission → another HR member, or the CEO / Deputy if none (H-04). Self-submission only. |
| T5 | Visibility | Employee: own; head: own department (view only, no submitting for others, Q-T1); HR: all; CEO / Deputy: all, read-only (C7). |
| T6 | Cost | Not stored (Q-T4). |
| T7 | Limits | Hours 0.5–500; end ≥ start; past dates, or future for a booked course. |
| T8 | Notifications | HR: new submission; employee: approved / rejected with the reason; nothing for the head. |
| R1 | Hiring head | The **exact** hiring department's head only (Q-R2). |
| R2 | Stages | HR only, incl. scheduling an interview; the head adds **interview notes** only (Q-R3). |
| R3 | Notes | `interview` (head + HR) and `general` (HR only). |
| R4 | CV | **PDF only** (no DOCX: no content check), ≤ 10 MB, private, served only as a signed download. |
| R5 | Candidate fields | Full name, phone, email, hiring department, job title (optional), source (referral / advert / other). No national id, no birth date. |
| R6 | Convert | HR converts an accepted candidate **once**, through the existing employee creation, pre-filled; the candidate links to the employee and becomes read-only. **Nothing onboarding-related starts.** |
| R7 | Purge (Q-R1) | 6 months after rejection: CV, notes, name and contacts deleted; the anonymous record keeps department, job title, source, stage dates and the rejection reason category. |
| R8 | Rejection reason | Required: a short list + "other", optional free text (deleted with the notes). |
| R9 | Notifications | Hiring head: "new candidate for your department", "interview scheduled"; HR: "interview notes added"; push generic. |
| CO1 | Register / edit | HR only, new sensitive `correspondence.manage` (Q-CO3). |
| CO2 | Non-confidential | HR, the CEO, the Deputy, the assignees (Q-CO2). Confidential: HR, CEO, Deputy and assignees, **never a person it concerns** (C4). |
| CO3 | Statuses | registered → assigned → in_progress → closed; assignees may set in_progress / closed; HR may reopen (audited); never deleted. |
| CO4 | Assignee rights | Status, attachments and comments only; subject, counterparty, dates, confidential flag and assignees are HR's. |
| CO5 | Replies | An outgoing letter may reference the incoming one it answers; shown only to people who see both. |
| CO6 | Due dates | Assignees reminded 1 working day before; overdue → HR daily until closed; confidential letters → generic text. |
| CO7 | Attachments | PDF / JPG / PNG ≤ 10 MB, up to 10 per letter, signed links. |
| X1 | Exports | Correspondence register (HR, CEO, Deputy) and trainings (HR) through the Exports module; no candidate export. |
| X2 | Dashboard | HR: "trainings to verify", "letters overdue"; head: "candidates in interview" (own department); each count = its linked list. |

### 0.4 Audit tier per module (owner, 2026-11-22; CLAUDE.md A.20)

| Module | Tier | Why |
|---|---|---|
| Custody clearance | **Full** | Former employees' obligations, write-offs, certificates |
| Dashboard | **Full** | Aggregates of every sensitive list (complaints, leave, salary must never leak) |
| Recruitment | **Full** | Candidates' personal data, CVs, interview notes |
| Correspondence | **Full** | Confidential letters, "concerns" exclusion, attachments |
| Employment-type filters | Light | A filter inside existing scope rules |
| Onboarding | Light | Checklists inside existing scope rules (the owner-only completion rule gets specs) |
| Training | Light | Courses and enrollments inside existing scope rules (certificates use the shared file rules) |

---

Role columns: **Emp** employee · **DH** department head (its managed subtree) · **HR** · **CEO** · **Dep** Deputy CEO ·
**SA** system admin · **SK** storekeeper.

---

## 1. Conflicts with existing decisions (not chosen silently)

| # | New requirement | Existing decision | Recommendation |
|---|---|---|---|
| C1 | Clearance: "if the employee was a department head, their pending approvals, evaluations and custody-follower role are reassigned" after the termination. | **P4** (`TerminateEmployee`): a manager **can't be terminated** while managing a department; HR must appoint a new manager first. | **Keep P4.** Appointing the new manager first already reroutes approvals (`RerouteOnOrganizationChange`); the clearance then only checks that nothing is left (evaluations, custody follower). Alternative: drop P4 and let the department run without a manager (approvals go up the tree) until one is appointed. |
| C2 | Trainees: add an "employment type" field (employee, trainee). | The field **already exists** (Phase 2) with four values: `permanent`, `fixed_term`, `part_time`, `trainee`, with a history table and leave-eligibility rules (`requiresEndDate()` for fixed-term and trainee). | **Keep the four values.** Phase 11 only adds the filter and grouping in lists, reports, exports and the dashboard. |
| C4 | Correspondence: confidential letters visible to "HR, the CEO, the Deputy CEO and the assigned people". | Complaints exclude **parties** (V17, H-18, H-25); H-04 "nobody acts on own record". Nothing like it exists for letters yet. | Add one rule: a confidential letter can be marked **"concerns"** one or more employees; those people (and, if they hold HR, they too) don't see it. Q-C2. |
| C6 | Onboarding tasks owned by "the employee" (e.g. read the handbook). | "Nobody acts on their own record." | Allow it **only** for tasks of kind `employee` (self-acknowledgement); HR tasks about the employee stay with someone else. Q-O2. |
| C7 | Training: "HR sees all". | The CEO and Deputy hold `employees.view_all` (they see every employee file). | **DECIDED:** the CEO and the Deputy see everyone's trainings, read-only. |

---

## 2. Dashboard (= F1) · group 2

1. **Data model:** none (computed per request; cached per viewer for 60 s at most, keyed by user id).
2. **Endpoints:** `GET dashboard` → `{widgets: [{key, value, link, as_of}]}`; the widget set depends on the viewer.

| Account | Widgets |
|---|---|
| Employee | my leave balance, my pending requests, my attendance today, unacknowledged circulars, my open onboarding tasks |
| Department head | team present / absent / late today, team on leave today (no type), pending approvals for me, overdue requests in my subtree, evaluations due |
| HR | attendance today (company), on leave today, pending approvals at HR steps, overdue requests, contracts ending in 30 days, open renewal cases, quarantined punches, open clearances, overdue onboarding tasks, low stock, open correspondence due this week |
| CEO / Deputy | headcount (by department, employment type), attendance rate today, decisions waiting for me (terminations, resets, warnings / renewals, letters), complaint counters exactly as `ComplaintVisibilityService` (the Deputy: its monthly counts) |
| Storekeeper | requests ready to hand over, low stock, pending custody returns |
| System admin | none employee-related (an empty dashboard, never a 5xx) |

3. **Permission matrix:** every counter = the `total` of the list the viewer may open for it, with the same scope and
   filters (and the link opens that list).
4. **Risks:** a counter computed with its own query (drift from the list: reveals hidden rows); restricted leave revealed
   by counts ("2 on sick leave"); complaint counters for complaints the viewer can't see; confidential correspondence
   counted for non-readers; salary sums.
5. **Auditor tests first:** for each account type and widget: `value == total of the linked list`; leave counters show
   no type for managers / CEO / Deputy; complaint counters == the visible complaint list (including parties excluded);
   no financial aggregates; SA → no employee widgets, no 5xx.
6. **Notifications:** none.
7. **Open question:** Q-D1.

## 3. Custody clearance and clearance certificate (براءة ذمة) · group 2

**Behaviour:** termination is **not** blocked by an incomplete clearance (as today). On `EmployeeTerminated` (after
commit; for protected accounts after the CEO / Deputy approval, V19) a clearance with its checklist is created. Items
done automatically by existing termination steps are recorded as done (pending leave, administrative needs and
fingerprint corrections are already cancelled, E6). HR completes the rest; reminders run until complete. The certificate
PDF is issued only when every item is complete and is archived in the employee's file. The account is closed at
termination as today. Nothing is ever deleted.

1. **Data model:** `clearances` (id, `employee_id` UNIQUE, `terminated_at`, `status` open | complete, `opened_at`,
   `completed_at`, `completed_by_user_id`, `certificate_document_id` NULL); `clearance_items` (id, `clearance_id`,
   `kind` (custody_record, item_request, leave_request, administrative_need, fingerprint_correction, memo, delegation,
   evaluation_as_evaluator, custody_follower, manual), `subject_type` / `subject_id`, `status` pending | done |
   written_off | not_applicable, `resolved_by_user_id`, `resolved_at`, `note`). A new **system document type**
   "clearance certificate" (hidden from managers like the other system types). DB triggers: no delete.
2. **Endpoints:**

| Method | Path | Purpose |
|---|---|---|
| GET | `clearances?status=` | Open / complete clearances |
| GET | `clearances/{id}` | Checklist with each item's link (custody record, request, …) |
| POST | `clearances/{id}/items/{item}/resolve` `{status, note}` | Mark done / not applicable (custody items are completed by the custody return / write-off flows) |
| POST | `clearances/{id}/items` `{title, note}` | Add a manual item |
| POST | `clearances/{id}/certificate` | Issue the PDF (422 while any item is pending); archives it as an employee document |
| GET | `employees/{id}/clearance` | The employee's clearance (from the employee file) |

3. **Permission matrix:**

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| View clearances | — | — | all except its own | — | — | — | — | new `clearance.manage` (HR, sensitive) |
| Resolve / add items | — | — | all except its own | — | — | — | — | H-04: an HR member's clearance by another HR member, else CEO / Deputy |
| Return custody of a terminated employee | — | — | write-off | — | — | — | return | existing custody flows; never to self (H-04, G-11) |
| Issue certificate | — | — | all except its own | — | — | — | — | all items complete, under a row lock |
| Read the archived certificate | own* | — | all | view | view | — | — | system document type rules (*the account is closed; HR hands a copy) |

4. **Risks:** issuing a certificate while an item is reopened or a new custody record appears (race); writing off custody
   just to finish quickly; reassigned work landing on the **subject** of a request or on someone outside the H-08 rules;
   the checklist exposing complaint data (a handler's open complaints: **never** an item; complaints continue with V22);
   the certificate PDF injection (escaped like letters); certificates re-issued after a correction.
5. **Auditor tests first:** certificate 422 while any item is pending, including a concurrent reopen; only HR (not
   DH / CEO / Deputy / SA / SK); an HR member can't resolve items of its own clearance; clearance created for protected
   terminations only after approval; no item, notification or PDF mentions complaints; custody write-off by the same HR
   member who holds the custody → 403; evaluation reassignment respects H-08; audit rows for every resolve and issue.
6. **Notifications:** HR members (not the subject): "Clearance opened for {employee}", a reminder every N working days
   until complete (setting), "Clearance complete, certificate issued". Employee name only; push shows the same (no
   custody detail).
7. **Open questions:** Q-C1 (P4, conflict C1), Q-CL2, Q-CL3.

## 4. Employment type (trainees) · group 2

1. **Data model:** none (exists: `employees.employment_type` + history).
2. **Endpoints:** `employment_type` filter on `GET employees`, attendance and leave lists, contracts, reports, exports;
   dashboard headcount by type.
3. **Permission matrix:** unchanged (the field follows each list's scope).
4. **Risks:** none new (no financial meaning).
5. **Auditor tests:** the filter can't widen a list's scope.
6. **Notifications:** none new. The renewal alert already covers a trainee contract with an end date (`requiresEndDate()`).
7. **Open question:** Q-E1 (trainee maternity eligibility, go-live item I2).

## 5. Onboarding · group 3

1. **Data model:** `onboarding_templates` (id, name, `employment_type` NULL, `department_id` NULL, `is_active`);
   `onboarding_template_tasks` (template_id, title_ar, title_en, description, `owner_kind` (hr | department_head |
   storekeeper | employee | user), `owner_user_id` NULL, `due_offset_days`, `sort`); `onboardings` (id, `employee_id`
   UNIQUE, template_id, `status` open | complete | cancelled, `started_at`); `onboarding_tasks` (onboarding_id, title,
   `owner_kind`, `owner_user_id` resolved at creation, `due_on`, `status` pending | done | skipped, `done_by_user_id`,
   `done_at`, `note`). Created automatically when an employee is created (or converted from a candidate), from the most
   specific active template (department + type, then type, then the default).
2. **Endpoints:** `GET/POST onboarding-templates`, `PATCH onboarding-templates/{id}` (+ tasks); `GET onboardings?status=`;
   `GET onboardings/{id}`; `GET onboarding-tasks?mine=1`; `POST onboarding-tasks/{id}/complete | skip | reopen`;
   `PATCH onboarding-tasks/{id}` (owner, due date); `GET employees/{id}/onboarding`.
3. **Permission matrix:**

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| Manage templates | — | — | ✔ | — | — | — | — | new `onboarding.manage` (HR) |
| View an onboarding | own | subtree | all except its own* | own | own | — | own | *its own: view only |
| Complete / skip a task | own `employee`-kind tasks | tasks it owns | tasks it owns + any task **not about itself** | tasks it owns | tasks it owns | — | tasks it owns | nobody completes HR tasks about themselves |
| Reassign / change due date | — | — | all except its own onboarding | — | — | — | — | |

4. **Risks:** task owners reading more of the new hire than needed (a task shows name, department, start date only);
   IDOR on tasks; completing a task one doesn't own; an HR member closing its own onboarding (account setup, device
   handover) without a second person.
5. **Auditor tests first:** owner-only completion; HR can't complete tasks of its own onboarding (except `employee`-kind
   acknowledgements); DH sees only its subtree; SA sees nothing; created exactly once on employee create and on candidate
   conversion; the task resource carries no profile fields beyond name / department / start date.
6. **Notifications:** each task owner: "New onboarding task for {employee}, due {date}"; overdue reminders to the owner;
   a daily summary of overdue tasks to HR. Push: the same short text.
7. **Open questions:** Q-O1, Q-O2.

## 6. Recruitment · group 3

1. **Data model:** `candidates` (id, `full_name`, `email`, `phone`, `department_id` (hiring department), `job_title_id`
   NULL, `source`, `stage` new | interview | accepted | rejected, `stage_changed_at`, `rejected_reason` NULL, `cv_path`
   (private disk), `converted_employee_id` NULL UNIQUE, `purge_after` NULL, `created_by_user_id`); `candidate_notes`
   (candidate_id, `author_user_id`, `kind` general | interview, `body`, `interview_at` NULL); `candidate_stage_events`
   (history). No system accounts for candidates. No national id or other sensitive personal data at the candidate stage.
2. **Endpoints:** `GET/POST candidates`, `GET/PATCH candidates/{id}`, `POST candidates/{id}/stage {stage, reason}`,
   `GET/POST candidates/{id}/notes`, `POST candidates/{id}/cv`, `GET candidates/{id}/cv-link` (signed),
   `POST candidates/{id}/convert` (creates the employee through the existing CreateEmployee; onboarding follows).
   A daily job purges expired candidates.
3. **Permission matrix:**

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| List / view candidates | — | its department (Q-R2) | all | — | — | — | — | new `recruitment.manage` (HR, sensitive) |
| Create / edit / change department | — | — | ✔ | — | — | — | — | the DH can't move a candidate into its reach |
| Change stage | — | interview (Q-R3) | ✔ | — | — | — | — | accepted / rejected by HR |
| Notes: read / add | — | its department's | all | — | — | — | — | interview notes: HR + that head only |
| CV upload / download | — | download (its department) | ✔ | — | — | — | — | signed link, re-checked |
| Convert to employee | — | — | accepted only, once | — | — | — | — | existing employee-creation rules |

4. **Risks:** cross-department reads (lists, search, notes, CV links) by heads; a head moving a candidate's department;
   malicious CV files (content-type check: PDF / DOCX only, size limit, served as attachment with `nosniff`); personal
   data kept forever; notes in the audit log readable by the system admin; double conversion; a candidate who is already
   an employee (internal move) (out of scope: use the existing transfer).
5. **Auditor tests first:** DH sees only its department's candidates, notes and CV (404 otherwise), including via search
   and filters; a DH can't change `department_id` or stage beyond what Q-R3 allows; CEO / Deputy / SA / SK / Emp → 403 /
   404; CV with a fake extension refused; signed CV link bound to the requester and re-checked; convert only accepted, only
   HR, once (concurrent); purge deletes the CV file and notes and keeps only an anonymous stage record; audit values of
   notes `[hidden]` for SA.
6. **Notifications:** the hiring head: "New candidate for {department}" and "Interview scheduled"; HR: "Interview notes
   added". Candidate name in-app; push generic ("Recruitment update").
7. **Open questions:** Q-R1 (retention), Q-R2, Q-R3.

## 7. Training · group 3

1. **Data model:** `training_courses` (id, title, provider, description, `starts_on`, `ends_on`, location, `is_internal`,
   `created_by_user_id`); `training_enrollments` (course_id, employee_id UNIQUE per course, `status` enrolled | completed |
   cancelled | no_show, `completed_on`, `certificate_document_id` NULL). Certificates are stored as employee documents of a
   new type "training certificate".
2. **Endpoints:** `GET/POST training-courses`, `GET/PATCH training-courses/{id}`, `POST training-courses/{id}/enrollments`
   `{employee_ids}`, `PATCH training-enrollments/{id}`, `POST training-enrollments/{id}/certificate`,
   `GET trainings` (scoped list), `GET employees/{id}/trainings`.
3. **Permission matrix:**

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| View courses and enrollments | own | subtree | all | all, read-only (C7) | all, read-only (C7) | — | own | new `training.manage` (HR); CEO / Deputy by role |
| Create / edit courses, enroll | — | — (Q-T1) | ✔ | — | — | — | — | |
| Set status / upload certificate | own certificate (Q-T2) | — | all **except its own** | — | — | — | — | H-04 |

4. **Risks:** IDOR on enrollments and certificates; an HR member marking its own training completed; certificate uploads
   (existing rules); course cost (financial: not stored, Q-T4).
5. **Auditor tests first:** scope per role; HR can't change its own enrollment; certificate links signed and re-checked;
   SA sees nothing; DH sees only its subtree.
6. **Notifications:** the employee (and its manager): "You are enrolled in {course} on {date}"; a reminder the day before;
   "Certificate added".
7. **Open questions:** Q-T1 … Q-T4.

## 8. Incoming and outgoing correspondence (الصادر والوارد) · group 3

1. **Data model:** `correspondence` (id, `direction` incoming | outgoing, `number` (e.g. `IN-2026-0001` /
   `OUT-2026-0001`, Q-CO1), `year`, `external_reference` (the sender's number) NULL, `letter_date`, `registered_on`,
   `counterparty`, `subject`, `summary`, `is_confidential`, `status` registered | assigned | in_progress | closed,
   `due_on` NULL, `in_reply_to_id` NULL, `created_by_user_id`); `correspondence_assignees` (correspondence_id, user_id,
   assigned_by, assigned_at, removed_at); `correspondence_concerns` (correspondence_id, employee_id) for C4;
   `correspondence_counters` (year, direction, last_number) for gapless numbering under a row lock; attachments through
   the existing attachment store; status history events. DB triggers: no delete; every change audit-logged (subject /
   summary values `[hidden]` for SA).
2. **Endpoints:** `GET correspondence?direction=&status=&assigned=me&q=&year=`, `POST correspondence`,
   `GET/PATCH correspondence/{id}`, `POST correspondence/{id}/assign` `{user_ids}`, `POST correspondence/{id}/unassign`,
   `POST correspondence/{id}/status`, `GET/POST correspondence/{id}/attachments`, `GET .../attachments/{a}/link` (signed).
3. **Permission matrix:**

| Resource / action | Emp | DH | HR | CEO | Dep | SA | SK | Rule |
|---|---|---|---|---|---|---|---|---|
| Register / edit / assign / close | — | — | ✔ | — | — | — | — | new `correspondence.manage` (HR, sensitive) |
| View non-confidential | assigned | assigned | all | all (Q-C1) | all (Q-C1) | — | assigned | |
| View confidential | assigned | assigned | all **except people it concerns** | all except it concerns them | all except it concerns them | — | assigned | owner + C4 |
| Update status of an assigned letter | assigned | assigned | ✔ | assigned | assigned | — | assigned | |

4. **Risks:** confidential letters leaking through counts, search, the dashboard, exports, notifications, the audit log,
   attachment links; an unassigned person keeping access; numbering races (duplicates or gaps); editing a closed record;
   attachments (existing content checks).
5. **Auditor tests first:** confidential letters invisible (404) to non-readers everywhere (list, `q` search, counts,
   dashboard, export, attachment link); removing an assignee removes access immediately; "concerns" exclusion (C4);
   concurrent registration yields unique, gapless numbers per year and direction; no DELETE route and the DB refuses
   deletes; SA sees nothing and audit values `[hidden]`; assignees can't edit fields reserved for HR.
6. **Notifications:** assignees: "Correspondence {number} assigned to you: {subject}"; for **confidential** letters a
   generic text ("A confidential letter was assigned to you", no subject, in-app, push and email alike); due-date
   reminders to assignees; overdue letters to HR.
7. **Open questions:** Q-CO1 … Q-CO3, Q-C2.

---

## 9. Open questions (details; the decision status is in §0)

| # | Question | Recommendation |
|---|---|---|
| Q-C1 (C1) | Terminating a department head: keep P4 (appoint the new manager first) or let the department run without one? | **Keep P4.** It already reroutes approvals; the clearance only verifies evaluations and the custody follower. |
| Q-CL2 | Pending requests at termination: cancelled automatically (today: leave, needs, corrections) or closed by HR? | **Automatic for every request type** (item requests and memos too), recorded as done items with reason "end of service". |
| Q-CL3 | A custody record found after the certificate was issued. | The certificate stays (it's archived history); a **new clearance item** reopens the clearance, and a new certificate supersedes the old one. |
| Q-D1 | Dashboard refresh. | Computed on request, cached up to 60 s per viewer; no live push. |
| Q-E1 | Trainees: anything beyond the filter? | Nothing else; confirm maternity eligibility for trainees with HR / legal (go-live item I2). |
| Q-O1 | Link onboarding tasks to real events (account created, store handover to the new hire)? | **Yes, for "account setup" and "device handover"** (auto-complete when the account / a handover exists); the others are manual. |
| Q-O2 (C6) | Tasks owned by the new employee (acknowledgements)? | Allow `employee`-kind tasks only (self-acknowledgement). |
| Q-R1 | Retention of rejected candidates. | **DECIDED: 6 months after rejection**, then the CV and notes are deleted and only an anonymous stage record remains (HR may delete earlier on the candidate's request). |
| Q-R2 | "Hiring department head": the exact department, or also heads up the tree? | **The exact department's head and the heads above it** (same subtree rule as other team screens). |
| Q-R3 | May the head move a candidate to "interview" and add interview notes? | **Notes yes; stage changes HR only** (the head recommends in a note). |
| Q-T1 | May heads enroll their staff? | **No**: they request it from HR (keeps one owner of the course list). |
| Q-T2 | May employees upload their own certificate? | **Yes, as "pending verification"**; HR verifies (never its own). |
| Q-T3 (C7) | CEO / Deputy see all trainings? | **DECIDED: yes, read-only.** |
| Q-T4 | Course cost? | **Not stored** (financial data, payroll out of scope). |
| Q-CO1 | Numbering: sequential per year **and per direction** (`IN-2026-0001`, `OUT-2026-0001`)? | **Yes**, gapless, with the sender's own number in `external_reference`. Sequential numbers reveal volume; acceptable for an official register (unlike complaints, H-19). |
| Q-CO2 | Who sees non-confidential correspondence beyond HR and assignees? | **The CEO and the Deputy** (they receive official letters); nobody else. |
| Q-CO3 | Who registers correspondence? | **HR only** (it is the administration); others are assigned. |
| Q-C2 (C4) | A confidential letter about a person (e.g. a legal notice about an HR member). | Add the "concerns" list: those people never see it, even if they hold HR. |

## 10. Build order and sizes (after Phase 10)

| Step | Module | Group | Size | Notes |
|---|---|---|---|---|
| 1 | Auditor: matrices + `security-spec` tests for the group-2 modules | 2 | M | before any code |
| 2 | Custody clearance + certificate | 2 | L | Q-C1, Q-CL2, Q-CL3 |
| 3 | Dashboard (F1) | 2 | M | uses clearance / onboarding counters when they exist |
| 4 | Employment type filters | 2 | S | parallel with step 2 |
| 5 | Auditor: matrices + tests for the group-3 modules | 3 | M | |
| 6 | Onboarding | 3 | M | Q-O1, Q-O2 |
| 7 | Recruitment (+ conversion → onboarding) | 3 | L | Q-R1 … Q-R3 |
| 8 | Training | 3 | M | Q-T1 … Q-T4 |
| 9 | Correspondence | 3 | L | Q-CO1 … Q-CO3, Q-C2 |
| 10 | Exports for every new list; docs (API changelog, FRONTEND_HANDOFF, FRONTEND_GUIDE, ERD, OpenAPI) | 2–3 | M | |

Sizes: **S** ≈ under a day, **M** ≈ 2–3 worker-days, **L** ≈ 4–6 worker-days; modules run in parallel on separate
workers once their auditor tests exist.

## 11. What the frontend gets

| Module | Endpoints | `abilities` (per record) |
|---|---|---|
| Dashboard | `GET dashboard` | — (each widget carries its `link`) |
| Clearance | `clearances`, `clearances/{id}`, `…/items/{item}/resolve`, `…/items`, `…/certificate`, `employees/{id}/clearance` | `resolve`, `add_item`, `issue_certificate` |
| Employment type | `employment_type` filter on lists, reports, exports | — |
| Onboarding | `onboarding-templates`, `onboardings`, `onboarding-tasks`, `employees/{id}/onboarding` | task: `complete`, `skip`, `reopen`, `reassign`; template: `edit` |
| Recruitment | `candidates`, `…/stage`, `…/notes`, `…/cv`, `…/cv-link`, `…/convert` | `edit`, `change_stage`, `add_note`, `upload_cv`, `convert` |
| Training | `training-courses`, `…/enrollments`, `training-enrollments/{id}`, `…/certificate`, `trainings`, `employees/{id}/trainings` | course: `edit`, `enroll`; enrollment: `set_status`, `upload_certificate`, `verify` |
| Correspondence | `correspondence`, `…/assign`, `…/unassign`, `…/status`, `…/attachments`, `…/link` | `edit`, `assign`, `change_status`, `add_attachment` |
| Notifications | — | iPhone: Web Push only from the Home Screen (manifest + service worker) |
