# Progress Tracker: HR Management System (Backend)

**Repository:** `team3messi/hr-back` (submodule of `team3messi/HR`)
**Frontend:** `team3messi/hr-front`, built by a teammate against the OpenAPI docs
**Last updated:** 2026-11-18

---

## How we work

1. **Discuss**: requirements are clarified before any code.
2. **Plan**: a written plan for each phase, approved before implementation.
3. **Build**: small slices, each with tests.
4. **Quality gate**: `composer check` (code style + static analysis + all tests). Nothing is pushed unless it passes.
5. **Ship**: every completed change is committed and pushed to `main`, and the root `HR` repo is updated to point at it.
6. **Review**: changes are reviewed after each module.

Engineering rules: [`CLAUDE.md`](../CLAUDE.md). Business rules: [`SYSTEM_STUDY.md`](SYSTEM_STUDY.md).

---

## Phase overview

| Phase | Scope | Status |
|---|---|---|
| 0 | Project setup & foundations | ✅ Done |
| 1 | Organization & hierarchy, users & roles, employee profiles & documents, work calendar, audit log, settings | ⏳ Next |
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
| Hexagonal structure under `src/` + Shared kernel (Clock port, UUID v7 identifiers, base exceptions) | ✅ |
| Automated architecture tests enforcing the hexagonal rules | ✅ |
| Quality gate: Pint + Larastan (level 8) + Pest, via `composer check` | ✅ |
| Documentation: README, PROGRESS, ERD, SYSTEM_STUDY | ✅ |

**Tests:** 25 passing (Unit, Feature on PostgreSQL, Architecture).

---

## Key decisions log

| Date | Decision |
|---|---|
| 2026-11-18 | Stack: Laravel (JSON API) + React (separate repo) + PostgreSQL |
| 2026-11-18 | Strict Hexagonal Architecture (Ports & Adapters), enforced by automated tests |
| 2026-11-18 | Entity IDs are UUID v7, generated in the domain |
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
