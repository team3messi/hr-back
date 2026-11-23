# hr-back

Backend for the company **HR Management System**: an internal portal for employees, department managers,
HR/administration and executive management.

It is a **pure JSON API** (Laravel 13, PHP 8.5, PostgreSQL 18), built with a **Laravel-native modular
architecture** using the **Action pattern**. The React frontend lives in the sibling repository `hr-front`.

| Document | Purpose |
|---|---|
| [`docs/README.md`](docs/README.md) | **Index of all documentation** |
| [`docs/FRONTEND_HANDOFF.md`](docs/FRONTEND_HANDOFF.md) | **Start here (hr-front):** per account type, generated from the code |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | Server setup, backups, keys, monitoring (with `.env.production.example`) |
| [`SECURITY_AUDIT.md`](SECURITY_AUDIT.md) | Security audit; **§7 is the mandatory pre-launch checklist** |
| [`CLAUDE.md`](CLAUDE.md) | Agreed engineering rules and architecture |

---|---|
| [`docs/SYSTEM_STUDY.md`](docs/SYSTEM_STUDY.md) | System study: roles, modules and business rules |
| [`docs/PROGRESS.md`](docs/PROGRESS.md) | Progress tracker: phases, status, decisions, open questions |
| [`docs/ERD.md`](docs/ERD.md) | Database diagram (Mermaid), kept in sync with migrations |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | **Server setup, backups, APP_KEY rules, monitoring** (with `.env.production.example`) |
| [`docs/FRONTEND_HANDOFF.md`](docs/FRONTEND_HANDOFF.md) | **Per account type (hr-front):** menu, screens, actions, notifications and special rules, generated from the code |
| [`docs/FRONTEND_GUIDE.md`](docs/FRONTEND_GUIDE.md) | **Start here (hr-front):** screens per module, who sees what, flows, notifications, gotchas |
| [`docs/openapi.json`](docs/openapi.json) | Full OpenAPI 3.1 (Swagger) spec: import into Swagger Editor / Postman or generate an API client; refresh with `composer docs:openapi` |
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

The API has about 290 operations across all modules (Phases 1–9): see `docs/FRONTEND_GUIDE.md` for the screens and
`docs/openapi.json` (or `/docs/swagger` locally) for every endpoint. Send `Accept-Language: ar` (default) or `en` to
choose the response language.

## Quality gate

Every change must pass the gate before it is pushed:

```bash
composer check          # Pint (style) → Larastan level 8 (static analysis) → Pest (all tests, 8 parallel processes)
composer fix            # auto-fix code style
composer test           # tests only (excludes the open security specs)
composer test:security  # the auditor's exploit tests still tagged `security-spec` (open findings; empty when all are fixed)
composer docs:openapi   # refresh docs/openapi.json
```

If the database runs out of lock memory with other test runs in parallel, use `php artisan test --parallel --processes=4`.

Test suites (Pest):

| Suite | What it covers | Database |
|---|---|---|
| `Feature` | API endpoints, workflows and business logic, using Laravel factories (most tests live here) | PostgreSQL `hr_test` |
| `Unit` | Pure calculations, only where helpful | none |
| `Architecture` | Lightweight code conventions | none |
| `Security` | The independent auditor's exploit tests (`tests/Security/`, owned by the auditor: see CLAUDE.md A.15) | PostgreSQL `hr_test` |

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

## Deployment notes

Full guide: [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md). Before go-live, **every item of the pre-launch checklist in
[`SECURITY_AUDIT.md`](SECURITY_AUDIT.md) §7 must be done** (it is mandatory), and `php artisan hr:production-check` must pass.
It also fails on active demo accounts (`@demo.test`), active accounts with a known demo / default password
(`ProductionCheckCommand::DEMO_PASSWORDS`) and any `Demo*Seeder` without the `RefusesProduction` guard; demo seeders
throw when `APP_ENV=production`.

Decisions to make when the server is set up (hosting: cloud, decision C7):

- **HTTPS** everywhere (the refresh-token cookie is `Secure`; hr-front and the API must be on the same site).
- **Reverse proxy / TLS terminator:** trust it (`$middleware->trustProxies(at: [...])` with `X-Forwarded-For`), otherwise
  `$request->ip()` is the proxy's address and the fingerprint device's IP allow-list (T8) won't work.
- **ZKTeco device (ADMS push):** many models can only push over plain HTTP. Expose `/iclock/*` accordingly and protect it
  with the registered serial number and the device's allow-list (T8); how the device reaches the server is decided before go-live.
- **Scheduler:** run `php artisan schedule:run` every minute (approval reminders/escalations, leave accrual, attendance
  computation, token pruning). **Queue worker:** run `php artisan queue:work database --tries=3 --backoff=60 --max-time=3600` (emails, Web Push, attendance recalculation); see `docs/DEPLOYMENT.md`.

### ZKTeco device setup (ADMS push)

1. Register the device in the HR system first (`POST /api/v1/attendance/devices`, system_admin or HR): its **serial
   number** (device: Menu → System Info → Device Info), a name/location, and `allowed_ips` as required by the connection method chosen before go-live.
2. On the device (Menu → COMM. → Cloud Server Setting; names vary slightly by model):
   - Server Mode = **ADMS**, Enable Domain Name = **ON**
   - Server Address = the API host name only (e.g. `hr-api.<company-domain>`, no `http://`, no path)
   - Server Port = **443** with HTTPS = ON if the model supports it, otherwise **80**
   - Enable Proxy Server = OFF
3. Device date/time = Baghdad local time (the server sends TimeZone=3).
4. Check: within a minute `last_seen_at` is filled in `GET /api/v1/attendance/devices`, and punches appear (unknown
   fingerprint IDs go to the unmatched list for HR to link). Numeric fingerprint IDs ignore leading zeros (`0007` = `7`).

For a plain-HTTP-only model, the proxy must serve `/iclock/*` on port 80 **without redirecting to https** (devices don't
follow redirects).

### Go-live checklist

- [ ] **Device connection decided and tested on the real iFace950 Plus** (owner, 2026-11-22: no VPN on the router, no relay
      box, no static IP; the method is decided at the end), including offline buffering; only then `HR_DEVICE_PUSH_ENABLED=true`.
- [ ] Verify the ZKTeco model supports ADMS and whether it can push over HTTPS.
- [ ] Set `HR_ADMIN_EMAIL` / `HR_ADMIN_PASSWORD`, run `php artisan migrate --force && php artisan db:seed --force`.
- [ ] HR enters opening leave balances (D9) and links any unmatched fingerprint IDs.
- [ ] Verify maternity eligibility for trainees with HR/legal (I2).
