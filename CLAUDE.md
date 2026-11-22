# hr-back — Project Rules

HR management system backend for an internal company portal: employees, attendance (fingerprint device),
leave & requests with approvals, store & custody, memos, circulars, monthly evaluations & reports,
confidential complaints, contracts, thank-you letters and warnings. Payroll is out of scope (owner, 2026-11-20).

- **Stack:** Laravel (latest stable) · PHP (latest stable) · PostgreSQL (latest stable) · JSON API consumed by a
  separate React app (`hr-front`).
- **Repo layout:** root repo `team3messi/HR` contains two submodules: `hr-back` (this repo) and `hr-front`
  (built by a teammate).
- **Requirements:** Arabic functional spec (6 pages), summarized in `docs/SYSTEM_STUDY.md`.

---

## A. Working rules

1. **Cycle:** discuss → list all questions → user answers → written plan → user approves → build in small slices →
   `composer check` passes → auto commit & push → user reviews.
2. **Approval level:** user approves each phase's plan; check in after each module.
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
   - **Safety guard:** push only when `composer check` (Pint + Larastan + Pest) passes. Never push failing code.
     If something fails, fix it or stop and report.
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
13. **Zero assumptions / ask first (no silent decisions):**
    - Never guess, assume or decide a missing business rule, edge case, data design, API shape, or anything not
      covered by the spec or by this file.
    - Before writing code or executing a plan, list **all** questions and ambiguities upfront and wait for explicit answers.
    - **Boundary:** purely mechanical details that follow an agreed convention (variable/file names, folder placement,
      standard Laravel idioms) do not need a question. Anything beyond that does.
14. **Parallel execution with up to 3 worker sub-agents:**
    - When a phase has independent slices (separate modules, tests, docs), split them into non-conflicting subtasks
      and run up to **3 workers in parallel**.
    - The lead (main session) is the orchestrator: assigns each worker its **own separate files**, and is the **only one**
      who edits shared files (`composer.json`, `composer.lock`, `docs/*`, `README.md`, migrations, routes, `bootstrap/*`,
      `CLAUDE.md`), runs `composer check`, and commits & pushes.
    - All workers share the same working folder on `main` (no branches, no worktrees).
    - The lead answers workers' routine technical questions using this file's conventions, and **escalates complex,
      business-rule or architectural questions to the user**.
    - Only split work that is truly independent; dependent work runs sequentially.
    - Workers run Pint, PHPStan and Pest **only on an explicit list of their own files/test paths**, never on a shared
      folder: a formatter run over a folder rewrites files other workers are editing at the same moment.
    - Each worker runs tests on its own database (`DB_DATABASE=hr_test_wN`) **and its own fake disk (`TEST_TOKEN=wN`)**
      so parallel runs don't collide (every `Storage::fake('local')` wipes the shared fake-disk folder otherwise).
15. **Security audits (owner rules, 2026-11-21):**
    - The audit runs in an independent session that didn't write the code; it never fixes its own findings.
    - Its exploit tests live in `tests/Security/` and **belong to the auditor**: workers must not change their
      assertions or setup. A worker who believes a test is wrong reports it; the auditor decides.
    - A test tagged `security-spec` asserts the safe behaviour of an open finding (it fails until fixed). The normal
      gate (`composer check`) excludes that group; `composer test:security` runs it.
    - A test leaves the `security-spec` group only after the auditor has reviewed the `tests/Security/` diff.
    - At the end of the fix phase the group must be empty, or every remaining test is listed with a reason in
      `SECURITY_AUDIT.md`.
16. **Latest stable versions only:** always install the latest stable versions of Laravel, PHP, PostgreSQL and every
    Composer package/tool. Check the current version before installing.

17. **Where docs live; no temporary files (owner, 2026-11-21):**
    - Documentation lives in `docs/` with its index `docs/README.md`; only `README.md`, `CLAUDE.md` and
      `SECURITY_AUDIT.md` stay at the root. Plans of built phases move to `docs/archive/` (same file names).
    - Doc file names are `UPPER_SNAKE_CASE.md`.
    - Temporary, draft, scratch or generated-for-one-use files (probes, dumps, logs, notes) are **never committed**:
      keep them outside the repository (the session scratchpad). `.gitignore` blocks the common ones.

18. **New module / new endpoint checklist (owner, 2026-11-22) — every worker reads it before coding.**
    The security audit's lessons, as rules. Use the shared building blocks; never re-implement them:

    | Need | Use (never re-implement) |
    |---|---|
    | "Is this my own record / am I a party?" | `Shared\Services\OwnRecordGuard` (ids are canonical: `CanonicalizeUuids` lower-cases every UUID at the boundary; compare models with `$a->is($b)` or canonical strings, never raw `===` on input) |
    | Who may see a list | Scope the query **first** (the viewer's own rows / managed subtree / `*.view_all`), **then** apply filters; filters only narrow. A filter id outside the scope → empty result, never extra rows and never a 403 that confirms existence. |
    | Hidden records | **Invisibility over refusal (M-1):** a record the viewer may not know about answers **404** everywhere (show, actions, sub-resources); never a 403 or a specific 422 that reveals it. Check "may this caller ever act here?" (403) **before** state checks (422). |
    | Sensitive fields | Omit the key (absent, not `null`) for viewers who may not see it: financial / salary through `Employees\Services\FinancialAttributeFilter`; restricted (medical) leave types through `LeaveType::visibleTo` with the one masked shape `{id: null, code: null, name: "Leave", unit}`; complaint data never leaves the Complaints module (no counts, names or ids in other modules, notifications, exports, audit logs). |
    | Files | Private disk only; uploads through `Requests\Services\AttachmentStore` rules (content-checked MIME, size limit); downloads only through a 5-minute signed link built with `EnsureSignedRequesterUsable::LINK_MINUTES` and its password stamp (`pw`), bound to the requester, re-checked at open, `Cache-Control: no-store`. |
    | Second-person approval | Store the proposal apart; the applied state keeps applying until approved; approver ≠ requester (`OwnRecordGuard`); CEO / Deputy only as the documented fallback; reject (with note) and withdraw; every step audited. Copy the schedule-override flow (`Calendar\Actions\{Save,Approve,DiscardPending}ScheduleOverride`). |
    | Audit | `Shared\Concerns\Auditable` on models, `Shared\Services\AuditLogger` for actions; personal / free-text / financial values are redacted for non-HR automatically (`AuditLogResource`): name new sensitive fields so the redaction catches them. Complaints never go to `audit_logs`. |
    | Numbers | `Shared\Services\DocumentNumber` (`PREFIX-YYYY-NNNN`, inside the transaction); never a custom counter. |
    | Buttons | `abilities` on every record resource, computed from the **same** policy / access method as the endpoint, named per `PHASE_10_PLAN.md` §6b; never from data the viewer can't see. |
    | Exports | Lists become exportable only through the Exports module (it runs the list's own route as the requester). |

    Before reporting, a worker checks: Policy for every action; FormRequest `authorize()` before validation; no
    `?? ''` on uuid columns (accounts without an employee record must get empty lists, never a 500); typed Resources
    and request bodies (the OpenAPI lint test); one module tag; the permanent sweep tests green (A.19, once they exist).
19. **Permanent sweeps (owner, 2026-11-22; PARKED until right before Phase 11 group 3, see `docs/NEXT_STEPS.md`):** tests that run on every route automatically, so a new route that
    breaks a rule fails the gate: the per-role route probe (no 5xx for any account type, incl. accounts without an
    employee record), the upper-case-id sweep (same answer for an upper-cased id), the OpenAPI lint (typed schemas
    and bodies, one tag), the abilities coverage check (every resource with `abilities` is in the auditor's
    flag-vs-endpoint harness), and the signed-route check (every signed route carries `EnsureSignedRequesterUsable`).
    A new route or resource registers its fixture in the sweep registry; an unknown route fails the sweep.
20. **Risk-based audit (owner, 2026-11-22):** the independent auditor still writes the tests first, but by risk:
    **full** (matrix review, specs, re-verification with bypass attempts) for modules touching personal or financial
    data, complaints, accounts / roles, files, approvals or two-person flows, and aggregates of those (dashboard,
    exports); **light** (matrix review + specs for the module's own rules only, relying on the sweeps; no bypass round
    unless the review flags a risk) for simple CRUD inside existing scope rules. The tier of each module is written in
    its phase plan.

---

## B. Technical decisions

1. **API:** Laravel as a pure JSON API under `/api/v1`. No Blade/Inertia UI.
2. **Auth:** Laravel Sanctum (SPA cookie auth if same domain as the frontend, otherwise tokens).
3. **Authorization:** `spatie/laravel-permission` for roles and permissions + Laravel Policies. Department scoping and
   financial-field hiding are enforced by Policies, query scopes and API Resources.
4. **Approvals:** one generic, configurable workflow engine for all request types (chain editable from the admin panel).
5. **Architecture:** Laravel-native modular architecture with the Action pattern. See section C.
6. **Audit log from day one:** approvals, every read of a confidential complaint, delegations, settings changes.
7. **Deletion:** soft deletes on important records. **Complaints can never be deleted.**
8. **Background work:** Laravel queues (database driver initially) + scheduler for reminders and escalations.
9. **Notifications:** in-app + email first, web push next, SMS later.
10. **Files:** Laravel Storage (local disk now, S3-compatible later), private, served via signed URLs.
11. **Quality tools:** Pest, Laravel Pint, Larastan (level 8).
12. **Testing:** Pest **feature tests** test API endpoints, workflows and business logic directly against the
    PostgreSQL test database (`hr_test`) using Laravel factories. **Unit tests** only where helpful (pure calculations).
    Time-dependent behavior is tested with `$this->travelTo()`.
13. **API docs:** auto-generated OpenAPI (Scramble). This is the contract with the teammate building `hr-front`, so keep it accurate.
14. **Localization:** API messages in Arabic (default) and English.
15. **Database:** PostgreSQL in a Podman container for local development and tests.
16. **IDs:** UUID v7 primary keys via Eloquent's `HasUuids` trait.

---

## C. Laravel-native modular architecture (Action pattern)

Relies 100% on Laravel's native ecosystem: Eloquent ORM and relationships, `HasUuids`, Form Requests, API Resources,
Events/Listeners, Jobs, Policies and the Service Container. No hexagonal layers, mappers or in-memory repositories.

```
hr-back/
├── app/                 ← Laravel bootstrapping only (base controller, AppServiceProvider)
├── database/            ← ALL migrations, factories and seeders (central)
└── src/Modules/         ← namespace Modules\
    ├── Shared/          ← cross-module code: base classes, WorkCalendar, audit log, settings
    └── <ModuleName>/    ← e.g. Organization, Employees, Leave, Attendance, Complaints, ...
        ├── Models/              Eloquent models
        ├── Actions/             one class per business operation (e.g. ApproveLeaveRequest)
        ├── Services/            only for logic shared by several actions (e.g. WorkCalendar)
        ├── Http/
        │   ├── Controllers/     thin API controllers
        │   ├── Requests/        Form Requests (validation)
        │   └── Resources/       API Resources (JSON transformation)
        ├── Policies/
        ├── Events/  Listeners/  Jobs/      (when needed)
        ├── Providers/<Module>ServiceProvider.php   registers routes, policies, events
        └── routes.php           module API routes (mounted under /api/v1)
```

**Conventions:**
1. **Controllers are thin:** authorize → validate (Form Request) → call one Action → return an API Resource.
   No business logic and no direct DB queries in controllers.
2. **Business logic lives in Actions** (one public `handle()` method per operation). `Services/` only for logic reused
   by several actions.
3. Every module has its own ServiceProvider (registered in `bootstrap/providers.php`) and its own `routes.php`.
4. Migrations, factories and seeders live in the central `database/` folders. Models in modules declare their factory
   explicitly (`#[UseFactory]` / `newFactory()`).
5. Use `now()` for time; tests freeze it with `$this->travelTo()`. Weekend days and holidays always come from the
   `WorkCalendar` service, never hardcoded.
6. **Lightweight automatic rules** (Pest architecture tests): `declare(strict_types=1)` everywhere in `src/`,
   no debug helpers (`dd`, `dump`, `ray`, ...), controllers don't use the `DB` facade, models extend Eloquent `Model`,
   Form Requests extend `FormRequest`, Resources extend `JsonResource`.

---

## D. Build order

0. Setup: Laravel skeleton, Postgres container, Sanctum, Pest/Pint/Larastan, module structure, docs
1. Foundation: organization & hierarchy, users & roles, employee profile & documents, work calendar, audit log, settings
2. Workflow engine & requests: leave/hourly leave with balances, delegation, notifications
3. Attendance: fingerprint import, lateness/absence calculation, fingerprint-correction requests
4. Store & custody
5. Complaints
6. Monthly evaluations, monthly department reports, scheduler/reminders/escalation
7. Contracts, thank-you letters, warnings, circulars, memos
8. ~~Payroll~~: out of scope (not in the requirements document; owner decision 2026-11-20)

---

## E. Business facts (agreed)

- **Timezone:** `Asia/Baghdad`.
- **Weekend:** default is **Friday only**. Weekend days and official/public holidays must be **fully configurable**
  from system settings. Never hardcode them; always go through `WorkCalendar`.
- **Scale:** about 40 employees and 2 departments today. Design for growth (any number of departments and levels,
  pagination on every list endpoint, indexes on foreign keys and filter columns).
- **Frontend:** `hr-front` is built by a teammate; the OpenAPI docs are the contract.
- **`docs/PROGRESS.md`:** written in English, for the user's supervisor.

## F. Former open questions (all answered 2026-11-19)

Phase-by-phase business decisions for Phases 2–8: `docs/archive/ROADMAP_DECISIONS.md`.

| # | Topic | Answer |
|---|---|---|
| C1 | Payroll | **Out of scope** (owner, 2026-11-20): not in the requirements document. |
| C2 | Fingerprint device | **ZKTeco**, ADMS push to the server, file import as fallback. ⚠️ Verify ADMS support on the device. |
| C3 | Leave rules | Answered: see `docs/archive/ROADMAP_DECISIONS.md`, Phase 2. |
| C7 | Hosting | **Cloud / external server.** |
