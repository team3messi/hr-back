# Progress Tracker: HR Management System (Backend)

**Repository:** `team3messi/hr-back` (submodule of `team3messi/HR`)
**Frontend:** `team3messi/hr-front`, built by a teammate against the OpenAPI docs
**Last updated:** 2026-11-18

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
| 1 | Organization & hierarchy, users & roles, employee profiles & documents, work calendar, audit log, settings | 🔵 In progress: Stage 1 done ([plan](PHASE_1_PLAN.md)) |
| 2 | Approval workflow engine, leave & hourly-leave requests with balances, delegation, notifications | Planned |
| 3 | Attendance: fingerprint import, lateness/absence calculation, fingerprint-correction requests | Planned |
| 4 | Store (inventory) & custody | Planned |
| 5 | Complaints (3 confidentiality levels) | Planned |
| 6 | Monthly evaluations, monthly department reports, reminders & escalation | Planned |
| 7 | Contracts, thank-you letters, warnings, circulars, memos | Planned |
| 8 | Payroll (pending specification) | Blocked: needs requirements |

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

**Tests:** 7 passing (Feature on PostgreSQL, Architecture). Business-module tests start in Phase 1.

> **Note:** Phase 0 was first built with strict Hexagonal Architecture, then restructured on 2026-11-18 to the
> Laravel-native modular architecture after the decision below.

---

## Phase 1: Foundation 🔵

| Stage | Scope | Status |
|---|---|---|
| 1. Foundation (lead) | All Phase 1 tables, models, factories, seeders; roles & permissions; append-only audit log; settings; Arabic/English locale | ✅ Done (86 tests) |
| 2. Parallel build (3 workers) | W1 Identity & Audit API · W2 Organization & Employees API · W3 Documents & Calendar API | ⏳ Next |
| 3. Integration (lead) | Review, docs, OpenAPI check, quality gate, push | Planned |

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
| 2026-11-18 | Timezone `Asia/Baghdad`; default weekend Friday only; weekend days and official holidays fully configurable |
| 2026-11-18 | Scale: ~40 employees, 2 departments today; designed to grow |
| 2026-11-18 | Git: work directly on `main`; push only when the quality gate passes |
| 2026-11-18 | API documentation via OpenAPI (Scramble) is the contract with the frontend |

---

## Open questions

| # | Question | Needed before |
|---|---|---|
| C1 | Is payroll in v1? If so, what are the salary rules? (not in the requirements document) | Phase 8 |
| C2 | Fingerprint device brand/model; network connection or file export? | Phase 3 |
| C3 | Leave types, annual entitlement, accrual and carry-over rules | Phase 2 |
| C7 | Hosting target (company server or cloud) | Deployment |
