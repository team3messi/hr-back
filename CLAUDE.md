# hr-back — Project Rules

HR management system backend for an internal company portal: employees, attendance (fingerprint device),
leave & requests with approvals, store & custody, memos, circulars, monthly evaluations & reports,
confidential complaints, contracts, thank-you letters, warnings, and (later) payroll.

- **Stack:** Laravel (latest stable) · PHP 8.5 · PostgreSQL · JSON API consumed by a separate React app (`hr-front`).
- **Repo layout:** root repo `team3messi/HR` contains two submodules: `hr-back` (this repo) and `hr-front`
  (built by a teammate).
- **Requirements:** Arabic functional spec (6 pages), summarized in `docs/SYSTEM_STUDY.md`.

---

## A. Working rules

1. **Cycle:** discuss → written plan → user approves → build in small slices → tests pass → auto commit & push → user reviews.
2. **Approval level:** user approves each phase's plan; check in after each module. Small fixes need no approval.
3. **Decisions:** the user owns business and architecture decisions. Give one recommendation with reasons, not a menu.
4. **Surprises:** if something contradicts the plan or the spec, stop and ask. Never silently change course.
5. **Scope:** no unrequested refactors; no new Composer/npm packages without asking.
6. **Dangerous actions:** never drop databases, delete files outside the task, force-push, or rewrite history without explicit approval.
7. **Git workflow (submodules):**
   - **Never touch or modify `hr-front`.**
   - **Never create or switch branches.** Always commit and push directly to `main` (in both `hr-back` and the root `HR` repo).
   - After every change in `hr-back`, automatically: stage → commit (clear English message) → push to `main` inside
     `hr-back`; then return to the root `HR` repo: stage `hr-back` → commit → push to `main`, so the submodule pointer
     stays synced with the team. Do not wait to be asked.
   - **Safety guard:** push only when tests, Pint and Larastan all pass. Never push failing code. If something fails,
     fix it or stop and report.
   - Never commit `.env`, credentials, or any secret.
8. **Honesty:** report test results exactly as they are. Never present unfinished work as done; no fake TODO stubs.
9. **Language:** conversation in English and/or Arabic. Code, comments, commit messages and docs are in English.
10. **Rules live here.** Update this file when the user agrees on a new rule.
11. **Tracking:** in chat + `docs/PROGRESS.md`.
12. **Docs inside `hr-back`, created and kept updated automatically (part of every change, same commit):**
    - `README.md`: project overview, setup and run instructions.
    - `docs/PROGRESS.md`: workflow and progress tracker for the supervisor (phases, done / in progress / next, decisions, open questions).
    - `docs/ERD.md`: Mermaid ERD, updated whenever a migration is added or changed.
    - `docs/SYSTEM_STUDY.md`: system study: roles, permissions, modules and business rules from the spec.

---

## B. Technical decisions

1. **Architecture:** Laravel as a pure JSON API under `/api/v1`. No Blade/Inertia UI.
2. **Auth:** Laravel Sanctum (SPA cookie auth if same domain as the frontend, otherwise tokens).
3. **Authorization:** `spatie/laravel-permission` for roles, used only in Infrastructure behind an `AccessPolicy` port.
   Department scoping and field-level hiding (financial data) are enforced by use cases, not only in controllers.
4. **Approvals:** one generic, configurable workflow engine for all request types (chain editable from the admin panel).
5. **Architecture style:** Strict Hexagonal Architecture (Ports & Adapters). See section C.
6. **Audit log from day one:** approvals, every read of a confidential complaint, delegations, settings changes.
7. **Deletion:** soft deletes on important records. **Complaints can never be deleted.**
8. **Background work:** Laravel queues (database driver initially) + scheduler for reminders and escalations.
9. **Notifications:** in-app + email first, web push next, SMS later.
10. **Files:** Laravel Storage (local disk now, S3-compatible later), private, served via signed URLs.
11. **Quality tools:** Pest, Laravel Pint, Larastan.
12. **Testing:** Pest. See section C, Testing.
13. **API docs:** auto-generated OpenAPI (Scramble). This is the contract with the teammate building `hr-front`, so keep it accurate.
14. **Localization:** API messages in Arabic (default) and English.
15. **Database:** PostgreSQL in a Podman container for local development and tests.

---

## C. Strict Hexagonal Architecture (Ports & Adapters)

```
hr-back/
├── app/            ← Laravel bootstrapping only (providers, exception handler)
└── src/
    ├── Shared/     ← shared kernel: Clock, WorkCalendar, AuditLog, IDs, base exceptions
    └── <Module>/   ← Organization, Employees, Workflow, Leave, Attendance, Inventory,
         │             Complaints, Evaluations, Circulars, Memos, Contracts, ...
         ├── Domain/            100% pure PHP
         │   ├── Entities, Value Objects, Enums, Domain Events, domain services
         │   └── Ports/         Repository interfaces + service interfaces
         │                      (Notifier, FileStorage, AttendanceDevice, AccessPolicy, ...)
         ├── Application/       pure PHP; depends only on Domain
         │   ├── Commands/ + handlers   (write use cases)
         │   ├── Queries/  + handlers   (read use cases)
         │   └── DTOs
         └── Infrastructure/    adapters; the only layer that knows Laravel
             ├── Persistence/   Eloquent models, repository implementations, Mappers (Entity <-> Eloquent)
             ├── Http/          Controllers, Form Requests, API Resources, routes
             ├── Adapters/      mail/push notifier, file storage, fingerprint device, access policy, ...
             └── Providers/     Laravel service providers binding Ports → Adapters
```

**Hard rules (enforced by Pest architecture tests):**
1. **Domain** is 100% pure PHP: no `Illuminate\*`, no Eloquent, no facades, no Laravel helpers (`now()`, `config()`, ...).
2. **Application** is pure PHP and depends only on Domain (and `Shared`). No Laravel.
3. Dependencies point inward only: Infrastructure → Application → Domain.
4. Eloquent models live only in `Infrastructure/Persistence` and never leave it; Mappers convert to and from domain entities.
5. Controllers are thin: Form Request validates → build Command/Query → call its handler → return an API Resource.
6. Modules interact only through another module's Application commands/queries or through domain events, never by
   reading another module's tables or models directly.
7. Time comes from the `Clock` port and working-day math from `WorkCalendar`, never computed ad hoc.
8. Entity IDs are generated in the domain (UUID v7), so entities have identity before being saved.

**Testing (Pest):**
- **Unit tests:** pure Domain and Application tests using in-memory adapters, with no database and no Laravel.
  All business rules live here, especially complaint visibility for every role × level.
- **Feature tests:** Infrastructure and API tests against real PostgreSQL (repositories, endpoints, auth, permissions).
- **Architecture tests:** the hard rules above.

---

## D. Build order

0. Setup: Laravel skeleton, Postgres container, Sanctum, Pest/Pint/Larastan, architecture tests, docs
1. Foundation: organization & hierarchy, users & roles, employee profile & documents, work calendar, audit log, settings
2. Workflow engine & requests: leave/hourly leave with balances, delegation, notifications
3. Attendance: fingerprint import, lateness/absence calculation, fingerprint-correction requests
4. Store & custody
5. Complaints
6. Monthly evaluations, monthly department reports, scheduler/reminders/escalation
7. Contracts, thank-you letters, warnings, circulars, memos
8. Payroll (pending specification)

---

## E. Business facts (agreed)

- **Timezone:** `Asia/Baghdad`.
- **Weekend:** default is **Friday only**. Weekend days and official/public holidays must be **fully configurable**
  from system settings. Never hardcode them; always go through `WorkCalendar`.
- **Scale:** about 40 employees and 2 departments today. Design for growth (any number of departments and levels,
  pagination on every list endpoint, indexes on foreign keys and filter columns).
- **Frontend:** `hr-front` is built by a teammate; the OpenAPI docs are the contract.
- **`docs/PROGRESS.md`:** written in English, for the user's supervisor.

## F. Open business questions

| # | Question | Needed before |
|---|---|---|
| C1 | Is payroll in v1? If so, what are the salary rules? (not in the spec) | Phase 8 |
| C2 | Fingerprint device brand/model; network connection or file export? | Phase 3 |
| C3 | Leave types, annual entitlement, accrual and carry-over rules | Phase 2 |
| C7 | Hosting target (company server or cloud) | Deployment |
