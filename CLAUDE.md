# CLAUDE.md

Engineering guide for anyone changing this repository, people and AI coding assistants alike. Read it before the
first change. Details: [`CONTRIBUTING.md`](CONTRIBUTING.md) (workflow, tests, conventions),
[`docs/DECISIONS.md`](docs/DECISIONS.md) (business rules), [`docs/API.md`](docs/API.md) (API behaviour).

## Overview

hr-back is the JSON API (`/api/v1`) of an Arabic-first HR and administration system for one company. Laravel 13,
PHP 8.5, PostgreSQL 18. The web interface is the separate `hr-front` repository; the contract between the two is
`docs/openapi.json`, generated from the code by Scramble.

## Commands

```bash
docker compose up -d                                        # PostgreSQL 18 (hr, hr_test)
php artisan migrate --seed                                  # schema + roles, reference data, first admin
php artisan serve | queue:work | schedule:work              # API, queue worker, scheduler

vendor/bin/pint --test                                      # style          } the gate,
vendor/bin/phpstan analyse --no-progress --memory-limit=1G  # level 8        } also `composer check`
php artisan test --parallel --exclude-group=security-spec   # full suite     }
php artisan test tests/Feature/Leave                        # one folder
php artisan test --filter=SubmitLeaveRequest                # by name

composer fix              # apply Pint
composer docs:openapi     # regenerate docs/openapi.json after any API change
composer test:security    # open security specs (empty = "No tests found", the expected state)
```

Concurrent test runs on one machine need separate databases: `DB_DATABASE=hr_test_<n> php artisan test --parallel`.

## Where things live

```
app/                      Laravel bootstrapping only
bootstrap/app.php         middleware (locale, UUID canonicalisation), JSON exception rendering, /up
bootstrap/providers.php   one service provider per module
database/                 all migrations, factories and seeders (central, not per module)
routes/console.php        the scheduler (every recurring job and its time)
src/Modules/<Module>/     namespace Modules\<Module>
  Actions/                one business operation per class, public handle()
  Http/Controllers/       thin: authorize → validate → one action → resource
  Http/Requests/          Form Requests (authorize() runs before rules())
  Http/Resources/         API Resources, including the `abilities` flags
  Models/                 Eloquent models (UUID v7, explicit factories)
  Policies/               authorization per model; also feed `abilities`
  Services/               logic shared by several actions of the module
  Events/ Listeners/      cross-module reactions (notifications, rerouting, cache clearing)
  Jobs/ Console/          queued work and artisan commands
  Providers/              the module's service provider (routes, policies, listeners)
  routes.php | routes/    the module's /api/v1 routes
src/Modules/Shared/       audit log, settings, document numbering, labels dictionary, middleware, OpenAPI extensions
tests/                    Feature, Security, Architecture, Unit; Support/ holds the OpenAPI contract check
lang/{ar,en}/             every user-facing string, one file per module
docs/                     API.md, openapi.json, DECISIONS.md, DEPLOYMENT.md, ERD.md, …
```

`tests/Architecture` enforces: `declare(strict_types=1)`, no debug helpers, controllers without the `DB` facade,
actions with `handle()`, models / requests / resources extending the framework base classes.

## Key patterns

**List scoping.** Scope the query first (own rows, the departments the viewer heads with their subtrees, or a
`*.view_all` permission), then apply filters. A filter outside the scope returns an empty list, never extra rows and
never a revealing 403.

**404 for records the viewer may not see.** A record the viewer may not know exists answers 404 on every route (show,
actions, sub-resources, files), with the generic `http.not_found` message. 403 means "you can see it but may not do
this". Check "may this caller act here?" (403/404) before state checks (422). Complaints, evaluations, year summaries,
request history, HR imports and confidential correspondence always use 404.

**`abilities` flags.** Every record resource carries `abilities` (`{update: bool, approve: bool, …}`) computed from the
same policy as the endpoint, for this viewer and this record now. The frontend shows buttons only from them. A new
action means a new flag.

**Sensitive fields.** Omit the key, never send `null`: salary through `Employees\Services\FinancialAttributeFilter`;
restricted (medical) leave types through `LeaveType::visibleTo` with the masked shape
`{id: null, code: null, name: "Leave", unit}`; complaint data never leaves the Complaints module.

**Two-person approvals.** Sensitive changes are stored as a proposal and applied only when a second person approves:
the applied state stays as it is meanwhile; approver ≠ requester; the CEO / Deputy CEO only as the documented
fallback; the approver may reject with a note and the requester may withdraw; every step is audited. Used by schedule
overrides touching past days, fingerprint-device registration and IP changes, terminations of protected accounts,
password-reset requests. Follow `Calendar\Actions` (schedule overrides) for a new one.

**Approval engine (Workflow).** `Workflow\Services\ApprovalEngine` runs every approval-based request (leave,
administrative needs, fingerprint corrections, item requests, memos). Request models implement
`Workflow\Contracts\Approvable`; the engine locks the instance, calls the model's hooks inside the transaction, writes
the timeline and dispatches events after commit. Routing follows decision V29: employee → department manager → HR; a
manager's own request or a department without a manager → straight to HR; an HR member's own request → another active
HR member, and the Deputy CEO only when no other HR member is available. The CEO and the Deputy are never in these
chains. Reminders after 2 working days and escalation after 3 (LV-R17) run from `workflow:process-deadlines`; a
manager on leave keeps their approvals (V12); delegations let a manager hand their steps to one person for a period.

**Exports.** Lists become exportable only through the Exports module, which runs the list's own query as the
requester (same scope and masking). Excel / PDF files are queued (202, poll, 5-minute signed download link, deleted
after 24 h, 50,000 rows). JSON exports (V31) answer the rows at once, up to `HR_EXPORTS_JSON_MAX_ROWS` (10,000). Five
exports per user per 10 minutes, all formats. A queued job re-checks its requester (active, still permitted) before
writing anything.

**Go-live imports.** Store workbook (Store module) and HR imports (HrImports, V35) share one pattern: upload an .xlsx
(checked by content) → preview with per-row status and errors → choices for conflicting rows → confirm, all or
nothing (any `error` or unresolved `needs_choice` row → 422, nothing written). Values only, never formulas. Only the
uploader sees an import; a preview expires 30 minutes after it is ready (409 `import_expired`).

**Audit log.** Models use `Shared\Concerns\Auditable` (create / update / delete / restore); actions record business
events through `Shared\Services\AuditLogger`. Personal, free-text and financial values (salary included) are shown as
`"[hidden]"` to readers without HR (V11). Records that must be purged (candidates) or are confidential (complaints,
confidential correspondence) never store values in audit rows. Audit rows are never deleted (database trigger).

**Labels dictionary.** Every code the API returns (status, kind, level, type, role, permission, module …) has a phrase
in `GET labels`, built by `Shared\Labels\LabelCatalog` from `lang/*/labels.php` (V32). Screens never show a code. A new
enum case or code needs its Arabic and English label; a test fails otherwise.

**Notifications.** Send through `Modules\Notifications\Notifier`: in-app always, plus a queued email when the user has
an address, each copy in the recipient's saved language (not the request's). Inactive accounts are skipped. Never
notify the person who acted. Complaints, warnings, evaluations and renewals use generic texts (nothing private on a
lock screen or in an inbox). Every `url_path` must be a route hr-front serves.

**Bilingual API (V28).** `SetLocaleFromHeader` sets the language from `Accept-Language` (`ar` or `en`; default
`HR_API_DEFAULT_LOCALE`, English). Messages, validation errors and labels follow it. Emails and notifications follow
the user's saved language; PDF and Word documents are always Arabic. Every new string goes into both `lang/ar` and
`lang/en`.

**Other shared building blocks (never re-implement):** `Shared\Services\OwnRecordGuard` (is this the caller's own
record?), `Shared\Services\DocumentNumber` (gapless `PREFIX-YYYY-NNNN` inside the transaction), `Shared\Services\Settings`
(runtime settings: weekends, grace periods, timings), `Calendar\Services\WorkCalendar` (weekends and holidays, never hardcoded),
`Requests\Services\AttachmentStore` (upload rules), signed 5-minute file links bound to the requester
(`EnsureSignedRequesterUsable`). UUIDs are lower-cased at the boundary (`CanonicalizeUuids`): compare models with
`$a->is($b)`.

## Rules that are not negotiable

1. **`tests/Security` stays green.** Never weaken, skip or rewrite its assertions to make a change pass. If a test
   looks wrong, raise it; it changes only with the business decision it encodes.
2. **Business rules live in `docs/DECISIONS.md`** (and `docs/REQUIREMENTS.md`). Cite the decision id in code comments
   (`// V29: …`). If a rule is missing or ambiguous, ask before inventing one, then record the answer there.
3. **No secrets in git**: no `.env`, keys, passwords, tokens, real personal data or database dumps.
4. **No new Composer dependency without approval.** Run `composer audit` after an approved addition.
5. **The full gate before every push**: Pint, PHPStan, the full parallel suite. Report results exactly as they are.
6. **Never rewrite published history**: no force-push, no rebase of pushed commits. `main` is protected; work on a
   branch and open a pull request.
7. **Regenerate the OpenAPI document after every API change** (`composer docs:openapi`) and commit it with the change;
   add a `CHANGELOG.md` entry when the contract changes (mark breaking changes).
8. **Authorization before validation**, a policy for every action, and no business logic in controllers.
9. **Time** comes from `now()`; tests move it with `$this->travelTo()`. Dates are Asia/Baghdad.
10. **Nothing important is deleted**: soft deletes or status changes; complaints, correspondence, clearance records and
    the audit log are protected by database triggers.
