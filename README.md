# hr-back

The API of the company's HR and administration system: an internal portal for employees, department heads, HR, the
storekeeper, the system administrator and executive management (CEO, Deputy CEO) of one company.

hr-back is a **JSON-only API** (`/api/v1`). It is Arabic-first: business data, documents and emails are Arabic by
default, and every API message is available in Arabic and English (decision V28). The web interface is the separate
`hr-front` application; [`docs/openapi.json`](docs/openapi.json) is the contract between the two.

## Modules

Each module lives in `src/Modules/<Name>` with its own routes, models, actions, policies and service provider.

| Module | Covers |
|---|---|
| Identity | Sign-in, access and refresh tokens, passwords, user accounts, roles and permissions, reset requests |
| Organization | Department tree, job titles |
| Employees | Employee file, job history, salary, self-service profile, termination |
| Documents | Employee documents and document types |
| Contracts | Employment contracts and renewal / non-renewal cases |
| Calendar | Work schedules (versioned), holidays, schedule assignments and overrides, the working-day calendar |
| Attendance | Fingerprint devices, punches, imports, daily and monthly attendance, corrections |
| Leave | Leave types, balances and entitlements, leave requests, the leave calendar |
| Requests | Administrative needs, fault reports, attachments, the unified requests feed and request history |
| Workflow | Approval chains, the approval engine, the approvals inbox, delegations |
| Store | Catalog, stock, item requests, handovers, the store workbook import |
| Custody | Personal and department custody, rooms, inventory counts, import disputes |
| Clearance | The clearance checklist and certificate when an employee leaves |
| Complaints | Confidential complaints: encrypted, access-logged, never deleted |
| Performance | Monthly evaluations, cycles, the consistency report, year summaries |
| DepartmentReports | Monthly department reports |
| Letters | Letter templates, thank-you letters, warnings |
| Circulars | Circulars and acknowledgments |
| Memos | Memos and the issues they raise |
| Correspondence | Incoming and outgoing letters (IN / OUT registers, confidential handling) |
| Recruitment | Candidates, interviews, CVs, conversion to employees, retention purge |
| Training | Employee training records verified by HR, certificates |
| HrImports | One-time go-live imports: employees, opening leave balances, current contracts |
| Exports | Excel / PDF files and JSON list exports, scoped to the requester |
| Dashboard | Per-viewer counters, each equal to the list it links to |
| Notifications | In-app notifications, Web Push, and email when `MAIL_ENABLED=true` (off by default) |
| Shared | Audit log, settings, document numbering, the labels dictionary, shared middleware and services |


## Stack

| Part | Choice |
|---|---|
| Language / framework | PHP 8.5, Laravel 13 |
| Database | PostgreSQL 18 (UUID v7 primary keys) |
| Authentication | Laravel Sanctum access tokens (15 minutes) and a rotating refresh token in an HttpOnly cookie |
| Authorization | `spatie/laravel-permission` roles and permissions, Laravel policies |
| Files | Private disk only, served through 5-minute signed links |
| Documents | mPDF (PDF), OpenSpout (Excel), the company's Word templates |
| Background work | Database queue and the Laravel scheduler |
| Notifications | In-app, email, Web Push (VAPID, `minishlink/web-push`) |
| API documentation | Scramble (OpenAPI 3.1) |
| Quality | Pest, Laravel Pint, Larastan (PHPStan level 8) |

## Requirements

- PHP 8.5 (developed and tested on 8.5; `composer.json` accepts 8.3 or later) with the extensions `pdo_pgsql`, `bcmath`, `mbstring`, `intl`, `gd`, `zip`, `xml` (`dom`, `xmlreader`,
  `libxml`), `curl`, `fileinfo`, `openssl`, `ctype`, `tokenizer`; `gmp` is recommended (faster Web Push encryption).
- PostgreSQL 18.
- Composer 2.
- Docker or Podman for the local database (optional if you run PostgreSQL yourself).

## Installation (local)

```bash
# 1. PostgreSQL 18 with the `hr` and `hr_test` databases (user hr / password secret)
docker compose up -d                      # or: podman compose up -d

# 2. Dependencies and environment
composer install
cp .env.example .env
php artisan key:generate

# 3. A dedicated complaints encryption key (must differ from APP_KEY); paste the output into HR_COMPLAINTS_KEY in .env
php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'

# 4. The first system administrator: set these in .env before seeding
#    HR_ADMIN_EMAIL=admin@example.com
#    HR_ADMIN_PASSWORD=<initial password; change it after the first sign-in>

# 5. Schema and reference data
php artisan migrate --seed
```

`db:seed` creates the roles and permissions, the default work schedule, the leave types and approval defaults, the
system content (evaluation criteria, system document types, one letter template per kind) and the first system administrator from `HR_ADMIN_NAME`,
`HR_ADMIN_EMAIL` and `HR_ADMIN_PASSWORD`. Change that password after the first sign-in (V36: no forced change).

The database starts empty apart from this reference data: create departments, job titles and employees through the API, or load them with the HR go-live imports (see [`docs/API.md`](docs/API.md)). `php artisan hr:production-check` fails if any active account uses a known default password.

**Demo data (local only, never in production).** `php artisan db:seed --class=DemoDataSeeder` adds six demo departments
with heads, ~40 employees and three months of activity (attendance, leave, evaluations, warnings, circulars, store,
custody, rooms, requests) through the real actions, on top of what is there; it runs once. Demo accounts
`hr@`, `deputy@`, `head@`, `employee@` and `store@demo.test` share the password in `DemoDataSeeder::DEMO_PASSWORD`.

The compose file starts PostgreSQL with `max_locks_per_transaction=256` and `max_connections=300`, which parallel test
runs need. For an existing database: `ALTER SYSTEM SET max_locks_per_transaction = 256;` and restart PostgreSQL.

After pulling new code: `composer install && php artisan migrate && php artisan identity:sync-role-defaults`.

## Installation (server)

The full production guide, with every setting, the web server, queue worker, scheduler, backups and the go-live
checklist, is [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md). Read it before the first install. The core steps:

```bash
# 1. PostgreSQL 18: a role `hr` with a strong password and a database `hr` owned by it

# 2. Code and dependencies
git clone https://github.com/team3messi/hr-back.git /srv/hr-back && cd /srv/hr-back
composer install --no-dev --optimize-autoloader

# 3. Environment: copy .env.example, set every value marked "production" (DEPLOYMENT.md section 5)
cp .env.example .env && chmod 600 .env
#    APP_ENV=production, APP_DEBUG=false, APP_URL, FRONTEND_URL, DB_*, HR_COMPLAINTS_KEY_FILE,
#    HR_ADMIN_NAME / HR_ADMIN_EMAIL / HR_ADMIN_PASSWORD (the first system administrator)

# 4. Keys: generate APP_KEY and store it offline at once; install the complaints key file
#    (/etc/hr/complaints.key, owner root, group www-data, chmod 440) and back it up offline too
php artisan key:generate

# 5. Schema, production seeders (roles, reference data, first admin) and role defaults
php artisan migrate --force
php artisan db:seed --force
php artisan identity:sync-role-defaults

# 6. The first HR member (only the system admin exists so far, and it cannot create employees). Runs once:
#    creates the department and job title if missing, the employee and an hr account, and prints a one-time password
php artisan identity:create-first-hr --name="<full name in Arabic>" --email=<hr-email> --gender=<male|female>

# 7. HR signs in and adds the employees (or loads them with the go-live imports), the CEO among them; then the first
#    CEO is granted on the server; the CEO (or the system admin) grants the other protected roles in the app
php artisan identity:grant-role <ceo-email> ceo

# 8. File permissions (every file is private: do not run storage:link)
chown -R www-data: storage bootstrap/cache && chmod -R ug+rwX storage bootstrap/cache

# 9. Caches, then the checks that must pass before traffic is switched
php artisan optimize
php artisan about                 # Environment = production, Debug = OFF
php artisan hr:production-check
```

Then set up the web server (HTTPS only), the queue worker and the scheduler (DEPLOYMENT.md sections 6–8). After the
first sign-in, the system administrator changes the initial password and `HR_ADMIN_PASSWORD` is removed from `.env`.

**Updating a running server** (take a database backup first, and read `CHANGELOG.md` for one-time steps):

```bash
cd /srv/hr-back
php artisan down --retry=60
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan identity:sync-role-defaults
php artisan optimize
php artisan queue:restart
php artisan up
php artisan hr:production-check
```

## Running

| Process | Command |
|---|---|
| API | `php artisan serve` (http://localhost:8000) |
| Queue worker | `php artisan queue:work database --tries=3 --backoff=60` (emails, exports, large imports) |
| Scheduler | `php artisan schedule:work` (`php artisan schedule:list` shows every job) |

Email is off by default (`MAIL_ENABLED=false`, decision V37): notifications are in-app only and password resets go through HR. To turn it on, set the `MAIL_*` settings and `MAIL_ENABLED=true` (see `docs/DEPLOYMENT.md`).

Run the three in separate terminals. Without a queue worker, emails, queued exports and large imports wait in the
`jobs` table.

| URL | What |
|---|---|
| `/api/v1/...` | The API |
| `/docs/swagger`, `/docs/api`, `/docs/api.json` | Live API documentation (not available in production: 403) |
| `/up` | Health check (database, and the scheduler heartbeat when `HEALTH_SCHEDULER_MAX_MINUTES` is set) |

The API answers in English unless the request sends `Accept-Language: ar` (decision V28). Emails and notifications
follow each user's saved language; PDF and Word documents are always Arabic.

## Tests and quality gate

The gate must pass before every push:

```bash
vendor/bin/pint --test                                         # code style
vendor/bin/phpstan analyse --no-progress --memory-limit=1G     # static analysis, level 8
php artisan test --parallel --exclude-group=security-spec      # the full suite against PostgreSQL
```

`composer check` runs the three in order. Other scripts:

```bash
composer fix             # apply the code style
composer test:security   # open security specs (group security-spec); "No tests found" is the expected state
composer docs:openapi    # regenerate docs/openapi.json
```

| Suite | Covers | Database |
|---|---|---|
| `tests/Feature` | Endpoints, workflows and business rules, built with factories | PostgreSQL `hr_test` |
| `tests/Security` | Security regression tests: access to other people's records, scoping, masking, two-person rules | PostgreSQL `hr_test` |
| `tests/Architecture` | Conventions (strict types, thin controllers, actions with `handle()`, base classes) | none |
| `tests/Unit` | Pure calculations | none |

**OpenAPI contract check.** Every JSON response a feature test receives from `/api/v1` is validated against the
OpenAPI document generated from the current code: the route, the status and the body schema must be documented. The
`OPENAPI_CONTRACT` variable selects the mode: unset or `fail` (default, used by the gate) fails the test; `report`
appends each mismatch as a JSON line to the file named in `OPENAPI_CONTRACT_REPORT`; `off` disables the check.
`OPENAPI_CONTRACT_SPEC` checks against a given document instead of a freshly generated one.

**Security tests.** `tests/Security` must stay green. Its assertions encode the access rules and are changed only
together with the business decision they test.

Running several test runs at the same time on one machine: give each run its own database with
`DB_DATABASE=hr_test_<n>` (see [`CONTRIBUTING.md`](CONTRIBUTING.md)).

## Documentation

| Document | Contents |
|---|---|
| [`docs/API.md`](docs/API.md) | Using the API: authentication, conventions, errors, every screen's endpoints, exports, imports, notifications |
| [`docs/openapi.json`](docs/openapi.json) | OpenAPI 3.1 contract of every endpoint (316 paths) |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | Server setup, configuration, queue and scheduler, backups, upgrades, the go-live checklist |
| [`docs/DECISIONS.md`](docs/DECISIONS.md) | Register of the business decisions referenced in code and docs (V29, LV-R17, …) |
| [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md) | The original business requirements and the reason for each rule |
| [`docs/ERD.md`](docs/ERD.md) | Database diagrams per module and the full table list |
| [`CHANGELOG.md`](CHANGELOG.md) | Changes to the API contract, newest first |
| [`CONTRIBUTING.md`](CONTRIBUTING.md) | Branching, commits, the gate, testing and coding conventions |
| [`docs/SECURITY.md`](docs/SECURITY.md) | Security design, testing, operator duties, reporting a vulnerability |

## License

Proprietary. All rights reserved.
