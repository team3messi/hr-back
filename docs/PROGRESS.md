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
| 1 | Organization & hierarchy, users & roles, employee profiles & documents, work calendar, audit log, settings | ✅ Done ([plan](PHASE_1_PLAN.md)) |
| 2 | Approval workflow engine, leave & hourly-leave requests with balances, delegation, notifications, administrative-need requests, fault reports | ✅ Built and integrated ([plan](PHASE_2_PLAN.md)); final docs pass pending |
| 3 | Attendance: fingerprint import, lateness/absence calculation, fingerprint-correction requests | ✅ Built ([plan](PHASE_3_PLAN.md)) |
| 4 | Store (inventory) & custody | ✅ Built and cross-reviewed ([plan](PHASE_4_PLAN.md)) |
| 5 | Complaints (3 confidentiality levels + owner channel) | ✅ Built and cross-reviewed ([plan](PHASE_5_PLAN.md)) |
| 6 | Monthly evaluations, monthly department reports, reminders & escalation | 🔵 In progress ([plan](PHASE_6_PLAN.md)) |
| 7 | Contracts, thank-you letters, warnings, circulars, memos | 🔵 In progress ([plan](PHASE_7_PLAN.md)) |
| 8 | Payroll | Deferred: not in v1, decided after Phase 7 |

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
| 2026-11-18 | Phase 1 planned through 45 questions + 11 edge cases, all answered by the project owner ([plan](PHASE_1_PLAN.md)) |
| 2026-11-19 | Remaining phases: build Phase 1 first, then one 'big picture' question round for Phases 2–8 before Phase 2 |
| 2026-11-19 | Phase 1 completed: 23 additional decisions recorded during the build (S1–S23 in the [plan](PHASE_1_PLAN.md)) |
| 2026-11-19 | Roadmap round for Phases 2–8 completed: leave rules, attendance (ZKTeco, cloud), store, complaints, evaluations, letters; payroll deferred ([decisions](ROADMAP_DECISIONS.md)) |
| 2026-11-18 | Timezone `Asia/Baghdad`; default weekend Friday only; weekend days and official holidays fully configurable |
| 2026-11-18 | Scale: ~40 employees, 2 departments today; designed to grow |
| 2026-11-18 | Git: work directly on `main`; push only when the quality gate passes |
| 2026-11-18 | API documentation via OpenAPI (Scramble) is the contract with the frontend |

---

## Open questions

| # | Question | Needed before |
|---|---|---|
| C1 | Payroll | **Not in v1**; decided after Phase 7 (see `docs/ROADMAP_DECISIONS.md`). |
| C2 | Fingerprint device | **ZKTeco**, ADMS push to the server, file import as fallback. ⚠️ Verify ADMS support on the device. |
| C3 | Leave rules | Answered: see `docs/ROADMAP_DECISIONS.md`, Phase 2. |
| C7 | Hosting | **Cloud / external server.** |
