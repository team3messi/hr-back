# hr-back

Backend of the company **HR management system**: an internal portal for employees, department heads, HR,
the storekeeper and executive management (CEO, Deputy CEO).

A **pure JSON API** built with Laravel 13, PHP 8.5 and PostgreSQL 18, organised as Laravel-native modules with the
Action pattern. The React frontend lives in the sibling repository `hr-front`; the OpenAPI document is the contract
between the two.

## Documentation

| Document | Purpose |
|---|---|
| [`docs/README.md`](docs/README.md) | Index of all documentation |
| [`docs/SYSTEM_TREE.md`](docs/SYSTEM_TREE.md) | One-page map: modules, features, who uses what |
| [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md) | The original business requirements and why each rule exists |
| [`docs/DECISIONS.md`](docs/DECISIONS.md) | Register of every owner decision referenced in code and docs |
| [`docs/FRONTEND_GUIDE.md`](docs/FRONTEND_GUIDE.md) | For hr-front: screens, flows, notifications, special responses |
| [`docs/openapi.json`](docs/openapi.json) | OpenAPI 3.1 specification of every endpoint |
| [`docs/ERD.md`](docs/ERD.md) | Database diagrams per module and the full table list |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | Server setup, device setup, backups, monitoring, go-live checklist |
| [`CHANGELOG.md`](CHANGELOG.md) | API changes the frontend must follow |
| [`CONTRIBUTING.md`](CONTRIBUTING.md) | Coding, testing and security rules for developers |
| [`SECURITY.md`](SECURITY.md) | How to report a vulnerability |

## Stack

| Part | Choice |
|---|---|
| Language / framework | PHP 8.5, Laravel 13 |
| Database | PostgreSQL 18 (UUID v7 primary keys) |
| Auth | Laravel Sanctum access tokens + an HttpOnly refresh cookie |
| Authorization | `spatie/laravel-permission` roles and permissions + Laravel policies |
| Files | Private disk, served only through short-lived signed links |
| Documents | mPDF (PDF), OpenSpout (Excel), the company's Word templates |
| Background work | Database queue + the Laravel scheduler |
| Notifications | In-app, email and Web Push (VAPID) |
| API docs | Scramble (OpenAPI 3.1) |
| Quality | Pest, Laravel Pint, Larastan level 8 |

## Modules

Each module lives in `src/Modules/<Name>` (details: [`docs/SYSTEM_TREE.md`](docs/SYSTEM_TREE.md)).

| Module | Covers |
|---|---|
| Identity | Login, tokens, passwords, users, roles and permissions, reset requests |
| Organization | Departments tree, job titles |
| Employees | Employee file, contracts and salary, self-service, termination |
| Documents | Employee documents and document types |
| Calendar | Work schedules, holidays, schedule overrides, working-day calendar |
| Attendance | Fingerprint devices, punches, quarantine, daily and monthly attendance, corrections |
| Leave | Leave types, balances, entitlements, requests, leave calendar |
| Requests | Administrative needs, fault reports, attachments, the unified requests feed |
| Workflow | Configurable approval chains, approvals inbox, delegations |
| Store | Catalog, stock, item requests, handovers, the store workbook import |
| Custody | Personal and department custody, rooms, inventory counts, import disputes |
| Clearance | Custody clearance and the clearance certificate on termination |
| Complaints | Confidential complaints (encrypted, access-logged, never deleted) |
| Performance | Monthly evaluations, cycles, the consistency report |
| DepartmentReports | Monthly department reports |
| Letters | Letter templates, thank-you letters, warnings |
| Contracts | Contract renewals |
| Circulars | Circulars and acknowledgments |
| Memos | Memos and issues |
| Correspondence | Incoming and outgoing letters (IN / OUT numbering, confidential handling) |
| Recruitment | Candidates, interviews, CVs, conversion to employees, retention purge |
| Training | Employee trainings verified by HR, certificates |
| Exports | Excel / PDF exports and ready-made reports, scoped to the requester |
| Dashboard | Per-viewer counters, each equal to its linked list |
| Notifications | In-app notifications, email, Web Push |
| Shared | Audit log, settings, document numbering, shared services |

## Setup (development)

Requirements: PHP 8.5 (`pdo_pgsql`, `mbstring`, `xml`, `curl`, `zip`, `gd`), Composer 2, Docker or Podman.

```bash
# 1. PostgreSQL 18 (creates the `hr` and `hr_test` databases on first run)
docker compose up -d                  # or: podman compose up -d

# 2. Dependencies, .env, app key, migrations
composer setup

# 3. Roles, permissions, default schedule, reference data and the first system admin
#    (set HR_ADMIN_EMAIL and HR_ADMIN_PASSWORD in .env first)
php artisan db:seed

# 4. Run the API
php artisan serve                     # http://localhost:8000
```

**After every pull:** `composer install && php artisan migrate` (a missing migration shows up as 500 errors).

Podman without a compose provider:

```bash
podman volume create hr-postgres-data
podman run -d --name hr-postgres \
  -e POSTGRES_USER=hr -e POSTGRES_PASSWORD=secret -e POSTGRES_DB=hr -e TZ=Asia/Baghdad \
  -p 5432:5432 -v hr-postgres-data:/var/lib/postgresql \
  -v "$PWD/docker/postgres/init.sql:/docker-entrypoint-initdb.d/init.sql:ro,Z" \
  docker.io/library/postgres:18 -c max_locks_per_transaction=256
```

In the `local` environment, `db:seed` also creates **fake demo data** (3 departments, 11 employees). Demo accounts use
`@demo.test` addresses and the password `password1`. Demo seeders refuse to run in production, and
`php artisan hr:production-check` fails if a demo account or a known default password exists there.

## Environment

Development defaults are in `.env.example`; production starts from `.env.production.example` (see
[`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md)). The values that matter most:

| Variable | Purpose |
|---|---|
| `APP_KEY` | Encrypts complaint content and files: **losing it makes complaints unreadable** |
| `APP_TIMEZONE` | `Asia/Baghdad` |
| `HR_API_DEFAULT_LOCALE` | API language without an `Accept-Language` header: `en` (default) or `ar` |
| `APP_LOCALE` | Fallback language of emails and notifications (`ar`); each user's saved language wins |
| `DB_*` | PostgreSQL connection |
| `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS` | hr-front origin (links in emails, CORS) |
| `HR_REFRESH_COOKIE_*` | Refresh-token cookie (Secure, SameSite=Strict in production) |
| `HR_COMPLAINTS_KEY` | Dedicated complaint encryption key |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | Web Push (generate once per environment) |
| `HR_DEVICE_PUSH_ENABLED` | Accept fingerprint-device pushes (off until the device is set up) |
| `HR_ADMIN_*` | The first system admin created by `db:seed` |

Weekend days, holidays, grace periods, reminder timings and import limits are **system settings** edited in the app,
never environment variables.

## Running

| Process | Command |
|---|---|
| API | `php artisan serve` (development) / PHP-FPM behind nginx (production) |
| Queue worker | `php artisan queue:work database --tries=3 --backoff=60 --max-time=3600` |
| Scheduler | `php artisan schedule:run` every minute (`php artisan schedule:list` shows every job) |
| Production check | `php artisan hr:production-check` (must pass before traffic is switched) |

| URL | What |
|---|---|
| `/api/v1/...` | The API (versioned) |
| `/docs/swagger`, `/docs/api`, `/docs/api.json` | API documentation (development only; 403 in production) |
| `/up` | Health check (database and scheduler heartbeat) |

The API answers in English by default; send `Accept-Language: ar` for Arabic. Emails and notifications follow each user's saved language; PDF and Word documents are always Arabic. Every `/api/*` response is JSON.

## Tests

```bash
composer check           # the gate: Pint → Larastan level 8 → the full Pest suite (parallel)
composer test            # tests only
composer test:security   # open security specs (tests tagged `security-spec`); empty when nothing is open
composer fix             # auto-fix code style
composer docs:openapi    # regenerate docs/openapi.json
composer docs:types      # TypeScript types + Zod schemas for hr-front → storage/app/frontend-types/ (not committed)
```

| Suite | Covers | Database |
|---|---|---|
| `Feature` | Endpoints, workflows and business rules, with factories | PostgreSQL `hr_test` |
| `Security` | Exploit tests from the independent security review (`tests/Security/`) | PostgreSQL `hr_test` |
| `Architecture` | Code conventions (strict types, thin controllers, actions with `handle()`) | none |
| `Unit` | Pure calculations | none |

`composer test:security` exits non-zero with "No tests found" when no spec is open: that is the expected state.
Run tests in parallel (`php artisan test --parallel --processes=6`, the gate uses 12); PostgreSQL needs
`max_locks_per_transaction=256` (set in `compose.yaml`; an existing container: `ALTER SYSTEM SET max_locks_per_transaction = 256` and restart).

## Deployment

See [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md): server, `.env`, nginx, queue and scheduler, backups and restore
drills, monitoring, the fingerprint-device setup and the go-live checklist. The mandatory pre-launch security checklist
is §7 of [`docs/security/audit-2026-11.md`](docs/security/audit-2026-11.md).

## License

Proprietary: internal use by the company only.
