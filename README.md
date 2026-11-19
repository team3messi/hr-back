# hr-back

Backend for the company **HR Management System**: an internal portal for employees, department managers,
HR/administration and executive management.

It is a **pure JSON API** (Laravel 13, PHP 8.5, PostgreSQL 18), built with a **Laravel-native modular
architecture** using the **Action pattern**. The React frontend lives in the sibling repository `hr-front`.

| Document | Purpose |
|---|---|
| [`docs/SYSTEM_STUDY.md`](docs/SYSTEM_STUDY.md) | System study: roles, modules and business rules |
| [`docs/PROGRESS.md`](docs/PROGRESS.md) | Progress tracker: phases, status, decisions, open questions |
| [`docs/ERD.md`](docs/ERD.md) | Database diagram (Mermaid), kept in sync with migrations |
| [`docs/API_CHANGELOG.md`](docs/API_CHANGELOG.md) | Contract changes the frontend must follow |
| [`CLAUDE.md`](CLAUDE.md) | Agreed engineering rules and architecture |

---

## Requirements

- PHP **8.5** with extensions `pdo_pgsql`, `mbstring`, `xml`, `curl`, `zip`
- Composer **2**
- Docker **or** Podman (for PostgreSQL)

## Setup

```bash
# 1. Start PostgreSQL 18 (creates the `hr` and `hr_test` databases on first run)
docker compose up -d          # or: podman compose up -d

# 2. Install dependencies, create .env, generate the app key and run migrations
composer setup

# 3. Seed roles, permissions, the default schedule and the first system_admin
#    (set HR_ADMIN_EMAIL / HR_ADMIN_PASSWORD in .env first)
php artisan db:seed

# 4. Run the API
php artisan serve             # http://localhost:8000
```

In the `local` environment, `db:seed` also creates **fake demo data** (3 departments, 11 employees, demo document
types). Demo accounts use the password `password1`: `hr@demo.test`, `admin@demo.test`, `ceo@demo.test`,
`it.manager@demo.test`, `support.manager@demo.test`, `employee1@demo.test` … `employee6@demo.test`,
`sysadmin@demo.test`. Demo data never runs in other environments.

Default local database credentials (development only) are in `.env.example`: user `hr`, password `secret`, port `5432`.

### Podman without a compose provider

```bash
podman volume create hr-postgres-data
podman run -d --name hr-postgres \
  -e POSTGRES_USER=hr -e POSTGRES_PASSWORD=secret -e POSTGRES_DB=hr -e TZ=Asia/Baghdad \
  -p 5432:5432 -v hr-postgres-data:/var/lib/postgresql \
  -v "$PWD/docker/postgres/init.sql:/docker-entrypoint-initdb.d/init.sql:ro,Z" \
  docker.io/library/postgres:18
```

## Useful URLs

| URL | What |
|---|---|
| `GET /api/v1/...` | API (versioned) |
| `GET /docs/swagger` | **Swagger UI**, the contract for `hr-front` |
| `GET /docs/api` | Same OpenAPI document in Scramble's viewer |
| `GET /docs/api.json` | Raw OpenAPI spec |
| `GET /up` | Health check |

The API currently has **50 endpoints** (Phase 1): authentication & accounts, roles & permissions, departments & job
titles, employees & contracts, documents, work calendar, settings and audit log. The interactive docs at `/docs/api`
are always up to date. Send `Accept-Language: ar` (default) or `en` to choose the response language.

## Quality gate

Every change must pass the gate before it is pushed:

```bash
composer check      # Pint (style) → Larastan level 8 (static analysis) → Pest (all tests)
composer fix        # auto-fix code style
composer test       # tests only
```

Test suites (Pest):

| Suite | What it covers | Database |
|---|---|---|
| `Feature` | API endpoints, workflows and business logic, using Laravel factories (most tests live here) | PostgreSQL `hr_test` |
| `Unit` | Pure calculations, only where helpful | none |
| `Architecture` | Lightweight code conventions | none |

Run one suite: `./vendor/bin/pest --testsuite=Feature`.

---

## Architecture

```
hr-back/
├── app/                 Laravel bootstrapping only
├── database/            ALL migrations, factories and seeders (central)
└── src/Modules/         namespace Modules\
    ├── Shared/          cross-module code: base classes, WorkCalendar, audit log, settings
    └── <ModuleName>/    e.g. Organization, Employees, Leave, Attendance, Complaints, ...
        ├── Models/              Eloquent models (UUID v7 keys via HasUuids)
        ├── Actions/             one class per business operation, with a handle() method
        ├── Services/            logic shared by several actions
        ├── Http/Controllers/    thin API controllers
        ├── Http/Requests/       Form Requests (validation)
        ├── Http/Resources/      API Resources (JSON transformation)
        ├── Policies/  Events/  Listeners/  Jobs/
        ├── Providers/           module service provider (routes, policies, events)
        └── routes.php           module routes, mounted under /api/v1
```

Request flow: **Controller** authorizes → **Form Request** validates → **Action** runs the business logic →
**API Resource** shapes the JSON.

Rules enforced automatically by `tests/Architecture`:

- `declare(strict_types=1)` in all module code; no debug helpers (`dd`, `dump`, `ray`, ...).
- Controllers have the `Controller` suffix and never use the `DB` facade.
- Models extend Eloquent `Model`; Form Requests extend `FormRequest`; Resources extend `JsonResource`.
- Every Action exposes a `handle()` method.

Full rules: [`CLAUDE.md`](CLAUDE.md), section C.

## Configuration notes

- Timezone: `Asia/Baghdad` (`APP_TIMEZONE`).
- Default locale: Arabic (`APP_LOCALE=ar`), fallback English.
- Weekend days and official holidays are **system settings**, never hardcoded (default weekend: Friday).
