# Progress Tracker: HR Management System (Backend)

**Repository:** `team3messi/hr-back` (submodule of `team3messi/HR`)
**Frontend:** `team3messi/hr-front`, built by a teammate against the OpenAPI docs
**Last updated:** 2026-11-19

---

## How we work

1. **Discuss**: requirements are clarified before any code.
2. **Questions first**: every open question and ambiguity is listed upfront and answered by the project owner. Nothing is assumed.
3. **Plan**: a written plan for each phase, approved before implementation.
4. **Build**: small slices, each with tests. Independent slices may run in parallel (up to 3 AI workers, coordinated by one lead).
5. **Quality gate**: `composer check` (code style + static analysis + all tests). Nothing is pushed unless it passes.
6. **Ship**: every completed change is committed and pushed to `main`, and the root `HR` repo is updated to point at it.
7. **Review**: changes are reviewed after each module.

Engineering rules: [`CLAUDE.md`](../CLAUDE.md). Business rules: [`SYSTEM_STUDY.md`](SYSTEM_STUDY.md).

---

## Phase overview

| Phase | Scope | Status |
|---|---|---|
| 0 | Project setup & foundations | ✅ Done |
| 1 | Organization & hierarchy, users & roles, employee profiles & documents, work calendar, audit log, settings | ✅ Done ([plan](archive/PHASE_1_PLAN.md)) |
| 2 | Approval workflow engine, leave & hourly-leave requests with balances, delegation, notifications, administrative-need requests, fault reports | ✅ Built and integrated ([plan](archive/PHASE_2_PLAN.md)); final docs pass pending |
| 3 | Attendance: fingerprint import, lateness/absence calculation, fingerprint-correction requests | ✅ Built ([plan](archive/PHASE_3_PLAN.md)) |
| 4 | Store (inventory) & custody | ✅ Built and cross-reviewed ([plan](archive/PHASE_4_PLAN.md)) |
| 5 | Complaints (3 confidentiality levels + owner channel) | ✅ Built and cross-reviewed ([plan](archive/PHASE_5_PLAN.md)) |
| 6 | Monthly evaluations, monthly department reports, reminders & escalation | ✅ Built and cross-reviewed ([plan](archive/PHASE_6_PLAN.md)) |
| 7 | Contracts, thank-you letters, warnings, circulars, memos | ✅ Built and cross-reviewed ([plan](archive/PHASE_7_PLAN.md)) |
| 8 | Payroll | ❌ Out of scope: not in the requirements document (owner decision, 2026-11-20) |
| 10 | Frontend essentials (abilities, salary, unified feed, attendance range, all-contracts list), Excel / PDF exports + 9 reports, typed OpenAPI, the security audit's Low items | ✅ Built, independently re-verified ([plan](PHASE_10_PLAN.md)) |
| 11 | **Group 2 ✅ built and re-verified:** dashboard, custody clearance, employment-type filters. Group 3 (onboarding, recruitment, training, correspondence): 📝 after go-live ([plan](PHASE_11_PLAN.md)) | 🚧 |
| 9 | Final review: role model v2 (CEO → Deputy CEO → HR → department head → employee) and review fixes | ✅ Built and cross-reviewed ([plan](archive/PHASE_9_PLAN.md)); independent security audit next |

---

## Phase 0: Project setup ✅

| Item | Status |
|---|---|
| Agreed engineering rules (`CLAUDE.md`) | ✅ |
| Laravel 13 skeleton (API only, versioned under `/api/v1`) | ✅ |
| PostgreSQL 18 in a container (`hr` + `hr_test` databases), `compose.yaml` | ✅ |
| Timezone `Asia/Baghdad`, default locale Arabic | ✅ |
| Packages: Sanctum (auth), Spatie Permission (roles), Scramble (OpenAPI docs) | ✅ |
| Laravel-native modular structure under `src/Modules/` (namespace `Modules\`), Action pattern | ✅ |
| Automated architecture tests for code conventions | ✅ |
| Quality gate: Pint + Larastan (level 8) + Pest, via `composer check` | ✅ |
| Documentation: README, PROGRESS, ERD, SYSTEM_STUDY | ✅ |

**Tests:** 7 passing (Feature on PostgreSQL, Architecture).

> **Note:** Phase 0 was first built with strict Hexagonal Architecture, then restructured on 2026-11-18 to the
> Laravel-native modular architecture after the decision below.

---

## Phase 1: Foundation ✅

| Stage | Scope | Status |
|---|---|---|
| 1. Foundation (lead) | All Phase 1 tables, models, factories, seeders; roles & permissions; append-only audit log; settings; Arabic/English | ✅ |
| 2. Parallel build (3 AI workers) | W1 login, accounts, roles, settings & audit API · W2 departments, employees & contracts API · W3 documents & work calendar API | ✅ |
| 3. Integration (lead) | Cross-review, security fixes, end-to-end test, full quality gate | ✅ |

**What the system can do now (API, 50 endpoints, documented at `/docs/api`):**
- **Login & accounts:** login by email or employee number; forced change of the temporary password; password reset by email;
  sessions expire after 30 days of inactivity; brute-force protection; HR issues temporary passwords; system admin manages
  roles and permissions per role.
- **Organization:** department tree with automatic manager rights over the whole subtree; job titles.
- **Employees:** create (with login account), edit, terminate, photo, job history, contracts; financial fields hidden from
  department managers; termination reason hidden from managers.
- **Documents:** typed documents with per-type manager visibility; secure 5-minute download links; soft delete and restore.
- **Work calendar:** configurable weekend (default Friday) and official holidays; multiple schedules and night shifts;
  employee > department (inherited down the tree) > company precedence; Ramadan-style temporary overrides; working-day
  calculations used by later phases.
- **Audit log:** every change, login, password event and document download, tamper-proof at database level.

**Quality:** 825 automated tests passing (including one end-to-end test of the whole flow through the API), static
analysis at the strictest practical level (Larastan 8) with 0 errors, code style enforced. A cross-review between the AI
workers found and fixed a privacy leak (permission checked before validation), race conditions (row locks), and
file-type hardening before release.

**Improvements after Phase 1 (2026-11-19):**
- **Login hardened at the frontend teammate's request:** 15-minute access tokens plus a rotating refresh token in a
  secure cookie (`HttpOnly; Secure; SameSite=Strict`) with theft detection; CORS restricted to the frontend.
  Two independent security reviews by the AI workers; all findings fixed.
- **Swagger UI** for the frontend at `/docs/swagger`; contract changes listed in [API_CHANGELOG.md](API_CHANGELOG.md).
- **Calendar review fixes:** a holiday typo could freeze day calculations (fixed + guarded); schedule hours are now
  versioned by date so past attendance keeps its hours; the weekend cannot be changed while schedules conflict.

**Known limitation (accepted):** moving an employee into a department at the exact moment that department is being
deactivated is not serialized. Very unlikely at the current scale; can be tightened later.

---

## Phase 2: Approval workflow, leave and requests ✅ (built)

- **Approval engine:** configurable chains (Administration), approver resolution up the department tree, managers on
  leave or replaced are skipped/re-routed automatically, conflict-of-interest rules (nobody approves their own request
  or two steps), last-resort approver so requests never get stuck, delegation, reminders after 2 and escalation after
  3 working days, "pending my action" inbox, tamper-proof timeline.
- **Leave:** annual (monthly accrual, carry-over), sick (with protected medical reports), unpaid, maternity, hourly
  (monthly quota); explicit eligibility per employment type (interns), pro-rating by actual schedule, opening balances
  and adjustments, automatic refunds when holidays are added, cancellation on termination, HR recording, leave
  calendar and team balances for managers.
- **Requests:** administrative needs (manager → Administration) and fault reports.
- **Notifications:** in-app + email in each user's language.
- **Quality:** 1365 automated tests including two end-to-end flows through the API; three cross-reviews between the AI
  workers found and fixed a medical-privacy leak, race conditions and a case where a request could get stuck.

---

## Phase 4: Store and custody ✅ (built and cross-reviewed)

- **Store:** catalog with fixed units and optional serial numbers. One append-only stock ledger (stock never goes
  below zero; deducted only at handover). Receipts, adjustments and write-offs. Low-stock alerts.
- **Item requests:** on the approval engine (manager → Administration). Personal or shared (department) requests;
  Administration may only lower quantities; partial handovers; direct handover without a request for e.g. new-hire
  kits (K1, K5, K6).
- **Handover records:** numbered, acknowledged by the recipient in the app; printable, with a signed scan (K2).
- **Custody:** personal and shared custody. Returns (damaged ones decided by Administration), write-offs, transfers
  with a new handover record, follow-up persons and scheduled inventory counts (K3, K7, K8).
- **Termination:** the termination warning shows open custody (K9). Fault reports can link to custody (K10). New
  `storekeeper` role (K11).
- **Tests:** 85 (Store 40, Custody 45) plus store notifications.

## Phase 5: Complaints ✅ (built and cross-reviewed)

- **Levels and routing:** four levels (normal, confidential, very confidential, owner channel). The level forced by
  the accused (1–5 people or departments) is applied automatically and can only be raised. Overdue complaints escalate
  to the Admin & HR director, never the CEO.
- **Privacy:**
  - An accused person never sees the complaint anywhere; hidden or unknown complaints are always 404.
  - Content and files are encrypted.
  - Notifications are content-free.
  - Complaints are not in the general audit log; a separate append-only access log records every read and action.
  - Complaints can never be edited or deleted (database triggers).
- **Workflow:** messages (shared or internal), forward, take, assign, close (final), disclosure of the outcome after
  closing, and CEO / owner delegations.
- **Oversight:** the owner's access-log oversight; the auditor's monthly counts ("<3" for small numbers). Role grants
  for ceo/owner are locked down (A23).
- **Tests:** 157, including the full role × level × party × state visibility matrix.

## Phase 6: Evaluations, department reports, reminders ✅ (built and cross-reviewed)

- **Evaluations:**
  - Monthly forms open on the 1st for everyone active on the last day and hired by the 15th (M1, M2).
  - Evaluator: the department manager; up the tree when there is none; a manager by the parent manager; a top-level
    manager by Administration. Forms can be reassigned (audited).
  - 5 criteria on a word scale, snapshotted per cycle (M4). Attendance is frozen on the form at submission.
  - Strict privacy: the employee (after submission), their managers and Admin/HR only; never the CEO; no grades in
    audit or notifications (M3).
  - Reopen until acknowledged, acknowledgment, one comment/objection within 5 working days, HR response.
- **Reports:** a consistency report (completion, grade distribution, identical-grade flag for 3+ employees; M5) and an
  automatic year-end summary (.5 rounds up, frozen after December; M6).
- **Department reports:** compiled automatically (attendance, leave, pending requests, evaluations, custody, circular
  acknowledgments), manager notes, refresh until submitted (M7).
- **Schedule:**
  - One combined month-end alert.
  - Daily reminders for 3 working days, one escalation on day 4, and a Late flag that stays (M1, M8, M9).
  - A department is complete only when both evaluations and the report are in.
- **Web Push:** to browsers / the PWA, next to in-app + email (M10).
- **Owner decisions after review:** a reopened evaluation moves the earlier comment/response to a history and gives a
  fresh comment window; the year summary freezes when December is complete (31 January at the latest), after which
  that year can't be reopened; private notification kinds push only a generic text.
- **Tests:** Performance 23, Department reports 20, plus push notifications.

## Phase 7: Contracts, letters, warnings, circulars, memos ✅ (built and cross-reviewed)

- **Letters:** HR-editable templates with placeholders. Arabic PDFs (mPDF) with frozen text, signed-copy upload and
  archiving into the employee file (G1).
- **Thank-you letters:** drafted by Administration or the CEO; the CEO's approval issues them; the employee
  acknowledges; managers see only that one was issued (G3).
- **Warnings:** a manager's recommendation or HR starts a case; the employee has 3 working days to respond; HR
  proposes; Administration decides; HR informs. Hidden from managers (G4).
- **Contract renewals:**
  - A daily job alerts HR + Administration 30 days before a contract ends.
  - HR recommends (reminded after 2 working days); Administration decides within 5 working days of the alert (daily
    reminder when late); HR informs, with an optional numbered letter archived into the file (G2).
  - Cases close by themselves when the employee leaves or the contract is renewed. Nobody acts on their own case.
    Managers are not involved.
- **Circulars:** a manager to their department subtree; Administration to department heads (acknowledgment required),
  everyone or chosen departments. Recipients frozen at publishing; reads and acknowledgments tracked; reminders every
  2 working days; withdraw with a reason. Acknowledgment counts feed the Phase 6 department report (G5).
- **Memos:** on the approval engine (manager → Administration). A leave memo becomes an approved leave at final
  approval (rules still apply; a failure blocks the approval). A problem memo becomes a tracked issue with a status
  history handled by Administration (G6).
- **Numbering:** one shared yearly service: TL, WR, CR, MM, IS, CL; handovers keep HO (G7).
- **Owner decisions after review:** nobody drafts or approves a thank-you letter for themselves (a letter to the CEO
  is approved by the owner); employees never see warning evidence or HR's proposal.
- **Tests:** Letters 40, Circulars 13, Memos 7, Contracts 11.

## Key decisions log

| Date | Decision |
|---|---|
| 2026-11-18 | Stack: Laravel (JSON API) + React (separate repo) + PostgreSQL |
| 2026-11-18 | ~~Strict Hexagonal Architecture~~ replaced the same day by a Laravel-native modular architecture with the Action pattern: faster to build and familiar to every Laravel developer on the team |
| 2026-11-18 | Primary keys are UUID v7 via Eloquent's `HasUuids` |
| 2026-11-18 | Testing: Pest feature tests against PostgreSQL with factories; unit tests where helpful |
| 2026-11-18 | Ask-first rule: no business rule, edge case or design detail is decided without the project owner's answer |
| 2026-11-18 | Work may be split across up to 3 parallel AI workers; one lead owns shared files, the quality gate and pushes |
| 2026-11-18 | Always use the latest stable versions of Laravel, PHP, PostgreSQL and all packages |
| 2026-11-18 | Phase 1 planned through 45 questions + 11 edge cases, all answered by the project owner ([plan](archive/PHASE_1_PLAN.md)) |
| 2026-11-19 | Remaining phases: build Phase 1 first, then one 'big picture' question round for Phases 2–8 before Phase 2 |
| 2026-11-19 | Phase 1 completed: 23 additional decisions recorded during the build (S1–S23 in the [plan](archive/PHASE_1_PLAN.md)) |
| 2026-11-19 | Roadmap round for Phases 2–8 completed: leave rules, attendance (ZKTeco, cloud), store, complaints, evaluations, letters; payroll deferred ([decisions](archive/ROADMAP_DECISIONS.md)) |
| 2026-11-18 | Timezone `Asia/Baghdad`; default weekend Friday only; weekend days and official holidays fully configurable |
| 2026-11-18 | Scale: ~40 employees, 2 departments today; designed to grow |
| 2026-11-18 | Git: work directly on `main`; push only when the quality gate passes |
| 2026-11-18 | API documentation via OpenAPI (Scramble) is the contract with the frontend |

| 2026-11-20 | Phase 4 decisions K1–K11 (store and custody) ([plan](archive/PHASE_4_PLAN.md)) |
| 2026-11-20 | Phase 5 complaint levels, visibility and privacy controls agreed ([plan](archive/PHASE_5_PLAN.md)) |
| 2026-11-20 | Phase 6 decisions M1–M10 (evaluations, reports, schedule, Web Push) ([plan](archive/PHASE_6_PLAN.md)) |
| 2026-11-20 | Phase 7 decisions G1–G7 (letters, renewals, circulars, memos, numbering) ([plan](archive/PHASE_7_PLAN.md)); owner: nobody acts on their own renewal case |
| 2026-11-20 | Owner: role-grant lock-down (only the owner grants ceo/owner; no self-promotion); an accused department also counts its manager; thank-you letters to the CEO approved by the owner; warning evidence hidden from the employee; evaluation reopen history and year-end freeze rule |
| 2026-11-20 | Payroll is out of scope: the requirements document doesn't include it (the only financial rules, hiding financial data from managers and no personal liability for shared custody, are built). v1 = Phases 0–7. |
| 2026-11-21 | Role model v2 (V1–V23): Administration merged into HR; no owner or auditor role; the Deputy CEO decides warnings and renewals, handles complaints against the CEO and gets the auditor's counts; one CEO and one Deputy CEO, enforced by the database; the decider is never the subject ([plan](archive/PHASE_9_PLAN.md)) |
| 2026-11-21 | Independent security audit (SECURITY_AUDIT.md): Phase 0–2 done by an independent auditor session; every finding rated Low-Med or higher fixed and verified by 170 exploit tests (tests/Security); G-04 device connection deferred, /iclock off; Low items next round, test first; pre-launch checklist mandatory |
| 2026-11-22 | Phase 10 built test-first (the independent auditor's specs before every item, then re-verification and bypass attempts): F2–F6, exports and 9 reports (same scope and masking as each list, queued, signed links, formula-injection safe), typed OpenAPI with one tag per module; owner decisions recorded in PHASE_10_PLAN.md (flags never reveal hidden records — invisibility (404) over refusals; salary visible to the employee and HR, plus the case decider; 90-day sessions; past schedule overrides — create, edit, delete — need a second person, with reject / withdraw); Low items fixed or accepted as risks (G-28, G-29, P-B16, P-B04, P-B06, G-30, P-A03) |

---

## Open questions

| # | Question | Needed before |
|---|---|---|
| C1 | Payroll | **Out of scope** (owner, 2026-11-20): the requirements document doesn't include it. |
| C2 | Fingerprint device | **ZKTeco**, ADMS push to the server, file import as fallback. ⚠️ Verify ADMS support on the device. |
| C3 | Leave rules | Answered: see `docs/archive/ROADMAP_DECISIONS.md`, Phase 2. |
| C7 | Hosting | **Cloud / external server.** |
