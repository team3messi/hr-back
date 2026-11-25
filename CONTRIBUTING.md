# Contributing to hr-back

Rules for everyone who changes this repository. Business rules live in [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md)
and the decision register [`docs/DECISIONS.md`](docs/DECISIONS.md); code comments cite decision ids from that register
(for example `V29`, `LV-R17`, `CLR-C1`). Security finding ids (`G-47`, `H-22`, …) are listed in
[`docs/SECURITY.md`](docs/SECURITY.md).

## 1. Working rules

1. **Business rules are decided, not guessed.** If a rule, edge case or API shape is not covered by
   `docs/DECISIONS.md` or `docs/REQUIREMENTS.md`, raise the open question with a recommendation, wait for the answer,
   record it in `docs/DECISIONS.md` with a new id, then build. Mechanical choices that follow these conventions need no
   question.
2. **Complete changes.** Each pull request carries the code, its tests, the documentation and the regenerated OpenAPI
   document together.
3. **No unrequested refactors** and **no new Composer dependencies** without approval. Keep Laravel, PHP, PostgreSQL
   and every package on their latest stable versions; run `composer audit` after adding or updating one.
4. **Language:** code, comments, commit messages and documentation in English; every user-facing string in both
   `lang/ar` and `lang/en`.
5. **No temporary files** in the repository (probes, dumps, logs, notes).

## 2. Branches and pull requests

- `main` is protected: no direct pushes. Every change goes through a pull request that CI has passed.
- Branch from the latest `main`; name branches by purpose: `feature/hr-imports-contracts`, `fix/leave-quote-half-day`,
  `docs/deployment-backups`.
- Keep a pull request to one subject. Describe what changed, why, the decision ids involved, and any change to the API
  contract (with its `CHANGELOG.md` entry).
- Never force-push a shared branch or rewrite published history. To update a branch with `main`, merge `main` into it
  or rebase only commits nobody else has pulled.
- Never commit `.env`, credentials, keys, real personal data or database dumps.

## 3. Commit messages

```
<scope>: <imperative subject, at most ~72 characters>

<body: why the change is needed and anything a reviewer must know; wrap at 100>
```

- Subject in the imperative mood ("Add", "Fix", "Reject"), no trailing period. The scope is optional and names the
  module or area: `Leave: Count half days in the quote`, `Exports: Count oversized JSON requests against the limit`,
  `Docs: Document the restore drill`.
- The body explains why, not what the diff already shows. Reference decision ids (`V31`) and finding ids (`G-30`).
- One logical change per commit.

## 4. The gate

Run before every push; CI runs the same on every push and pull request:

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress --memory-limit=1G
php artisan test --parallel --exclude-group=security-spec
```

`composer check` runs the three in order (`composer lint`, `composer analyse`, `composer test`). `composer fix` applies
the code style. After any change to an endpoint, request or resource also run `composer docs:openapi` and commit
`docs/openapi.json`.

## 5. Architecture

Laravel-native modules with the Action pattern; no hexagonal layers or repositories.

```
app/                 Laravel bootstrapping only
database/            all migrations, factories and seeders (central)
src/Modules/         namespace Modules\
  Shared/            cross-module code: audit log, settings, numbering, labels, middleware
  <Module>/          Models/ Actions/ Services/ Http/{Controllers,Requests,Resources}/ Policies/
                     Events/ Listeners/ Jobs/ Console/ Providers/ routes.php or routes/
```

- **Controllers are thin:** authorize → validate (Form Request) → call one Action → return an API Resource. No business
  logic and no `DB` facade in controllers.
- **Actions** hold the business logic, one public `handle()` per operation. `Services/` only for logic shared by
  several actions.
- Each module has its own service provider (registered in `bootstrap/providers.php`) and route files under `/api/v1`.
- Models declare their factory explicitly; UUID v7 keys (`HasUuids`); soft deletes on important records. Complaints,
  correspondence, clearance records and the audit log are never deleted (enforced by database triggers).
- Time comes from `now()`; weekends and holidays always from `Calendar\Services\WorkCalendar`, never hardcoded.
- `tests/Architecture` enforces `declare(strict_types=1)`, no debug helpers, thin controllers, actions with `handle()`
  and the framework base classes for models, requests and resources.

## 6. Shared building blocks (never re-implement)

| Need | Use |
|---|---|
| "Is this my own record / am I a party?" | `Shared\Services\OwnRecordGuard`. UUIDs are lower-cased at the boundary by `CanonicalizeUuids`; compare models with `$a->is($b)` |
| Who may see a list | Scope the query **first** (own rows / managed departments with their subtrees / `*.view_all`), **then** apply filters. A filter outside the scope gives an empty result, never extra rows or a revealing 403 |
| Hidden records | A record the viewer may not know about answers **404** everywhere (show, actions, sub-resources). Check "may this caller act here?" (403) before state checks (422) |
| Sensitive fields | Omit the key (absent, not `null`): salary through `Employees\Services\FinancialAttributeFilter`; restricted (medical) leave types through `LeaveType::visibleTo` with the masked shape `{id: null, code: null, name: "Leave", unit}`; complaint data never leaves the Complaints module |
| Files | Private disk only; uploads checked by content and size (`Requests\Services\AttachmentStore` rules); downloads only through a 5-minute signed link (`EnsureSignedRequesterUsable::LINK_MINUTES`) bound to the requester, re-checked when opened, sent with `Cache-Control: no-store`. Signed routes take a plain string id so an unknown id answers like an invalid signature |
| Second-person approval | Store the proposal separately; the applied state stays until approved; approver ≠ requester; CEO / Deputy CEO only as the documented fallback; reject (with a note) and withdraw; every step audited (pattern: schedule overrides in `Calendar\Actions`) |
| Approvals | `Workflow\Services\ApprovalEngine` with the `Approvable` contract; routing per decision V29 |
| Audit | `Shared\Concerns\Auditable` on models, `Shared\Services\AuditLogger` in actions. Personal, free-text and financial values are hidden from non-HR readers (V11); purged (candidates) or confidential data (complaints, confidential correspondence) never stores values in audit rows |
| Numbers | `Shared\Services\DocumentNumber` (`PREFIX-YYYY-NNNN`, gapless, inside the transaction) |
| Labels | Every code returned by the API has an Arabic and English phrase in `lang/*/labels.php`, served by `GET labels` (V32) |
| Notifications | `Modules\Notifications\Notifier` (in-app + email, in the recipient's language); never to the person who acted |
| Buttons | `abilities` on every record resource, computed from the same policy as the endpoint |
| Exports | Lists become exportable only through the Exports module, which runs the list's own query as the requester |
| Background jobs | A queued job re-checks its requester (active account, still holding the permission) before writing anything |

Before opening a pull request, check: a policy for every action; Form Request `authorize()` before validation; no
`?? ''` on UUID columns (accounts without an employee record get empty lists, never a 500); typed resources and
request bodies (the OpenAPI lint test); one OpenAPI tag per module (`Shared\OpenApi\ModuleTags`); both language files.

## 7. Testing

- **Feature tests** (Pest) exercise the API against PostgreSQL. Build data with **factories only**; never depend on
  seeded data. **Unit tests** only for pure calculations. Time-dependent behaviour uses `$this->travelTo()`.
- **Sweeps:** `tests/Feature/Security/AllRoutesRequireAuthTest` (every route requires authentication, with and without
  an `Accept` header) and `tests/Feature/Store/NoEmployeeListsTest` (no 5xx for any account type on any
  parameter-free route). A new signed route is added to the sweep's signed-route list.

### tests/Security

- `tests/Security` holds security regression tests for access rules: other people's records, list scoping, masking, two-person
  rules, files, approvals. It must be green before every push.
- Do not change the assertions or setup of an existing security test to make code pass. A test that seems wrong is
  raised and changed only together with the decision it encodes.
- A new feature touching personal or financial data, complaints, accounts and roles, files, approvals or two-person
  flows gets its security tests written before or with the code.
- A test describing a rule not yet implemented is tagged `security-spec`; the gate excludes that group and
  `composer test:security` runs it. When the code is done the tag is removed. At release the group is empty.

### Parallel databases

`php artisan test --parallel` creates one database per process from `DB_DATABASE` (`hr_test` →
`hr_test_test_1`, `hr_test_test_2`, …). When several runs happen at the same time on one machine, give each its own
database name:

```bash
DB_DATABASE=hr_test_2 php artisan test --parallel
```

`tests/Support/ParallelRunToken` adds that name to the process token, so each process gets its own database
(`hr_test_2_test_2_<p>`) and its own `Storage::fake` disk. Without `--parallel`, also set `TEST_TOKEN=<n>` (a short
label) so the fake disk differs from other sequential runs. PostgreSQL needs `max_locks_per_transaction=256` (set in
`compose.yaml`).

### OpenAPI contract check

`tests/Support/OpenApiContract` validates every JSON response a test receives from `/api/v1` against the OpenAPI
document, generated fresh from the current code (once per code change, shared by the parallel processes). It checks
that the route and method are documented, that the status is documented, and that the body matches the schema. A
failure reads `OpenAPI contract: <kind> <METHOD> <path> <status>: <detail>`, with `kind` one of `unknown_operation`,
`unknown_status`, `missing_schema` or `body_mismatch` (with the JSON pointer of the wrong value). Fix the documentation
(Scramble annotations), not the response, unless the response itself is wrong.

| `OPENAPI_CONTRACT` | Effect |
|---|---|
| unset or `fail` | A mismatch fails the test (default; used by the gate and CI) |
| `report` | Each mismatch is appended as one JSON line to the file in `OPENAPI_CONTRACT_REPORT`; tests do not fail on it |
| `off` | No check |

`OPENAPI_CONTRACT_SPEC=<path>` checks against a given document instead of the generated one. 5xx responses and
test-only closure routes are not checked.

## 8. Documentation

| File | Update when |
|---|---|
| `docs/openapi.json` | any endpoint, request or resource changes (`composer docs:openapi`) |
| `CHANGELOG.md` | the API contract changes (newest first; breaking changes marked) |
| `docs/API.md` | screens, flows, notifications or special responses change |
| `docs/ERD.md` | a migration is added or changed |
| `docs/DECISIONS.md` | a business rule is decided |
| `docs/DEPLOYMENT.md`, `.env.example` | a configuration variable, scheduled job or deploy step is added |

Documentation lives in `docs/`; file names are `UPPER_SNAKE_CASE.md`.
