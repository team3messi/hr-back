# Contributing to hr-back

Rules for everyone who changes this repository. Business rules live in [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md)
and the owner's decisions in [`docs/DECISIONS.md`](docs/DECISIONS.md); code comments refer to decision ids from that
register (for example `V7`, `Q-CL3`).

## 1. Working rules

1. **Plan first.** Business rules, edge cases, data design and API shape are the owner's decisions. Never guess a
   missing rule: list the open questions with a recommendation, wait for the answer, record it in
   `docs/DECISIONS.md`, then build. Purely mechanical choices that follow these conventions need no question.
2. **Small slices.** Each change is complete: code, tests, docs and the OpenAPI document in the same commit.
3. **No unrequested refactors** and **no new Composer packages** without approval. Use the latest stable versions of
   Laravel, PHP, PostgreSQL and every package; run `composer audit` after adding one.
4. **Git:** commit and push directly to `main` (no branches). Push only when `composer check` passes. Never force-push
   or rewrite history. Never commit `.env`, credentials or any secret. In the root repository `team3messi/HR`, pull
   first and move only the `hr-back` submodule pointer; `hr-front` belongs to its own team.
5. **Honesty:** report test results exactly as they are; never present unfinished work as done.
6. **Language:** code, comments, commit messages and documentation in English; API messages in Arabic (default) and
   English.
7. **No temporary files** in the repository (probes, dumps, logs, notes).

## 2. Architecture

Laravel-native modules with the Action pattern; no hexagonal layers or repositories.

```
app/                 Laravel bootstrapping only
database/            all migrations, factories and seeders (central)
src/Modules/         namespace Modules\
  Shared/            cross-module code: audit log, settings, numbering, WorkCalendar
  <Module>/          Models/ Actions/ Services/ Http/{Controllers,Requests,Resources}/ Policies/
                     Events/ Listeners/ Jobs/ Providers/ routes/
```

- **Controllers are thin:** authorize → validate (Form Request) → call one Action → return an API Resource. No business
  logic and no `DB` facade in controllers.
- **Actions** hold the business logic, one public `handle()` per operation. `Services/` only for logic shared by
  several actions.
- Each module has its own service provider (registered in `bootstrap/providers.php`) and route files under `/api/v1`.
- Models declare their factory explicitly; UUID v7 keys (`HasUuids`); soft deletes on important records; complaints,
  correspondence, clearance records and the audit log are never deleted (enforced by database triggers).
- Time comes from `now()`; weekends and holidays always from `WorkCalendar`, never hardcoded.
- `tests/Architecture` enforces: `declare(strict_types=1)`, no debug helpers, thin controllers, actions with `handle()`,
  base classes for models, requests and resources.

## 3. Shared building blocks (never re-implement)

| Need | Use |
|---|---|
| "Is this my own record / am I a party?" | `Shared\Services\OwnRecordGuard`; UUIDs are lower-cased at the boundary by `CanonicalizeUuids`, so compare models with `$a->is($b)` |
| Who may see a list | Scope the query **first** (own rows / managed department / `*.view_all`), **then** apply filters; a filter outside the scope gives an empty result, never extra rows or a revealing 403 |
| Hidden records | **Invisibility over refusal:** a record the viewer may not know about answers **404** everywhere (show, actions, sub-resources). Check "may this caller act here?" (403) before state checks (422) |
| Sensitive fields | Omit the key (absent, not `null`): salary through `Employees\Services\FinancialAttributeFilter`; restricted (medical) leave types through `LeaveType::visibleTo` with the one masked shape `{id: null, code: null, name: "Leave", unit}`; complaint data never leaves the Complaints module |
| Files | Private disk only; uploads checked by content and size (`Requests\Services\AttachmentStore` rules); downloads only through a 5-minute signed link (`EnsureSignedRequesterUsable::LINK_MINUTES`, bound to the requester, re-checked when opened, `Cache-Control: no-store`). Signed routes take a plain string id so an unknown id answers like an invalid signature |
| Second-person approval | Store the proposal separately; the applied state stays until approved; approver ≠ requester; CEO / Deputy only as the documented fallback; reject (with a note) and withdraw; every step audited (pattern: the schedule-override flow in `Calendar\Actions`) |
| Audit | `Shared\Concerns\Auditable` on models, `Shared\Services\AuditLogger` for actions; personal, free-text and financial values are hidden from non-HR readers; data that must be purged (candidates) or is confidential (complaints, confidential correspondence) never stores values in audit rows |
| Numbers | `Shared\Services\DocumentNumber` (`PREFIX-YYYY-NNNN`, gapless, inside the transaction) |
| Buttons | `abilities` on every record resource, computed from the same policy as the endpoint |
| Exports | Lists become exportable only through the Exports module, which runs the list's own query as the requester |
| Background jobs | A queued job re-checks its requester (active account, still holding the permission) before writing anything |

Before opening a change, check: a policy for every action; Form Request `authorize()` before validation; no `?? ''` on
UUID columns (accounts without an employee record get empty lists, never a 500); typed resources and request bodies
(the OpenAPI lint test); one OpenAPI tag per module (`Shared\OpenApi\ModuleTags`).

## 4. Testing

- **Pest feature tests** exercise the API against PostgreSQL with factories; **unit tests** only for pure calculations;
  time-dependent behaviour uses `$this->travelTo()`.
- **The gate:** `composer check` = Pint → Larastan level 8 → the full suite in parallel. It must pass before every push.
- **Sweeps:** `tests/Feature/Security/AllRoutesRequireAuthTest` (every route requires authentication, with and without
  an `Accept` header) and `tests/Feature/Store/NoEmployeeListsTest` (no 5xx for any account type on any parameter-free
  route). A new signed route is added to the sweep's signed-route list.
- **Parallel local runs:** when several people or processes test at once, give each run its own database
  (`DB_DATABASE=hr_test_<n>`, created like `hr_test`). That alone keeps concurrent runs apart: under `--parallel`
  ParaTest numbers its processes 1..N in every run, and `tests/Support/ParallelRunToken` adds the run's database name,
  so each process gets its own database (`hr_test_<n>_test_<n>_<p>`) and its own `Storage::fake` disk
  (`local_test_<n>_<p>`). Without `--parallel`, also set `TEST_TOKEN=<n>` (a short label, not a credential) so the fake
  disk differs from other sequential runs. Run Pint, PHPStan and Pest only on your own files: a formatter run over a
  shared folder rewrites files someone else is editing.
- **OpenAPI contract check** (`tests/Support/OpenApiContract`): every JSON response a test gets from `/api/v1` is
  validated against the OpenAPI document, generated fresh from the current code (once per code change, shared by the
  parallel processes). It checks that the route + method is documented, that the status is documented, and that the
  body matches the documented schema. A failure reads `OpenAPI contract: <kind> <METHOD> <path> <status>: <detail>`
  (`unknown_operation`, `unknown_status`, `missing_schema` or `body_mismatch`, with the JSON pointer of the wrong value).
  Fix the documentation (Scramble annotations), never the response, unless the response itself is wrong. Modes via
  `OPENAPI_CONTRACT`: unset or `fail` fails the test (the default, also in the gate); `report` appends each mismatch as
  a JSON line to the file in `OPENAPI_CONTRACT_REPORT` (`OPENAPI_CONTRACT_SPEC` checks against a given document
  instead); `off` disables it. 5xx responses and test-only closure routes are not checked.

## 5. Security process

1. **Independent review, tests first.** For every module that touches personal or financial data, complaints, accounts
   and roles, files, approvals, two-person flows or aggregates of those (full tier), a reviewer who did not write the
   code writes failing exploit tests in `tests/Security/` before the code exists. Simple CRUD inside existing scope
   rules gets a light review (specs for the module's own rules only).
2. A failing spec is tagged `security-spec`. `composer test:security` runs that group; the code is built until it
   passes.
3. The reviewer re-verifies the change, attempts bypasses (kept as permanent guard tests), and only then removes the
   tag. Developers never change the assertions or setup of `tests/Security/`; a test believed wrong is reported to the
   reviewer.
4. Before every push the full suite **and** the security group are green; at the end of a change the security-spec
   group is empty (or every remaining test is listed with a reason in the review record).
5. The review record is [`docs/security/audit-2026-11.md`](docs/security/audit-2026-11.md); finding ids (`G-47`,
   `H-04`, `PB-14`, `L-SI1`, …) resolve there.

## 6. Documentation

| File | Kept up to date when |
|---|---|
| `docs/openapi.json` | any endpoint, request or resource changes (`composer docs:openapi`) |
| `CHANGELOG.md` | the API contract changes (newest first; breaking changes marked) |
| `docs/FRONTEND_GUIDE.md`, `docs/FRONTEND_HANDOFF.md` | screens, flows, notifications or special responses change |
| `docs/ERD.md` | a migration is added or changed |
| `docs/DECISIONS.md` | the owner decides something |
| `docs/SYSTEM_TREE.md` | a module or feature is added |

Documentation lives in `docs/` (index: `docs/README.md`); file names are `UPPER_SNAKE_CASE.md`.
