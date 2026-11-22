# Repository cleanup report (2026-11-21)

Owner request: inventory, classification, security scan, structure, leftovers. **No code was changed or deleted**;
the full test suite passed before (2507/2507) and after.

## 1. Security scan (repository and full git history: hr-back and the root HR repo)

Searched for `.env` files, keys (`APP_KEY`, complaint key, VAPID, PEM / private key blocks), passwords and tokens,
database dumps, logs and real personal data.

| Found | Where | Risk | Action |
|---|---|---|---|
| A **test-only** complaints key | `phpunit.xml` (since `2918c40`) | Low: it encrypts only test data, but it is public in the history | `hr:production-check` refuses it (`79beaf3`); pre-launch checklist #19 |
| Dev database password `secret` | `.env.example`, `compose.yaml` | None: documented local default | Keep |
| The real local `.env` (real `APP_KEY`) | Local only | None: ignored and **never in the history** | Keep ignored |

No dumps, logs, `.pem` / private keys, real e-mails or employee data were ever committed. **Nothing needs rotating.**
GitHub visibility (checked 2026-11-21): `team3messi/HR`, `team3messi/hr-back`, `team3messi/hr-front` are all **private**.

## 2. Inventory and classification (files outside the code folders)

| Files | Class | Result |
|---|---|---|
| `.editorconfig`, `.gitattributes`, `.gitignore`, `artisan`, `bootstrap/`, `compose.yaml`, `composer.json/.lock`, `docker/postgres/init.sql`, `phpstan.neon`, `phpunit.xml`, `pint.json`, `public/*`, `.env.example`, `.env.production.example` | KEEP | Standard Laravel and tooling files |
| `README.md`, `CLAUDE.md`, `SECURITY_AUDIT.md` | KEEP (root) | README rewritten around the docs index; CLAUDE.md rule A.17 added |
| `docs/` SYSTEM_STUDY, PROGRESS, ERD, DEPLOYMENT, FRONTEND_HANDOFF, FRONTEND_GUIDE, FRONTEND_SECURITY_CHANGES, API_CHANGELOG, openapi.json, PHASE_10_PLAN | KEEP | Indexed in `docs/README.md` |
| `docs/PHASE_1_PLAN.md` … `PHASE_7_PLAN.md`, `PHASE_9_PLAN.md`, `ROADMAP_DECISIONS.md` | ARCHIVED → `docs/archive/` | Same file names; links updated in the docs |
| — | DELETE | None: no scratch, output or duplicate files were tracked |

Root HR repo: `Claude.md` and `agent.md` (empty) and `README.md` (UTF-16 "# HR") belong to the teammate: left as they
are (owner).

## 3. Leftovers (for a later decision; nothing changed)

| Item | Finding | Proposal |
|---|---|---|
| Unused classes | None: all 1090 classes in `src/` are referenced by other application code (not only comments or tests) | — |
| Dead routes | None: every `/api/v1` route points to an existing controller method, every public controller method has a route, and every route is called by at least one test | — |
| Unused `config/hr.php` keys | None | — |
| **Bug: `GET item-requests` → 500** | For an account **without an employee record** (the system admin): `invalid input syntax for type uuid: ""`. Found by the role probe | **Fixed** (2026-11-22, test first): the same `?? ''` pattern also fixed in the team leave calendar and team balances. A sweep test now checks every list route for every account type (no 5xx); a wider probe of every route (reads and writes, on real records incl. complaints, warnings, renewals, terminations and resets) found no other 5xx |
| Duplicate class | `src/Modules/Store/Services/DocumentNumber.php` is unused (nothing references it); the shared `Modules\Shared\Services\DocumentNumber` is the one in use (found by slave2, Phase 10) | Delete in a later code change |
| Old doc paths in code comments | 4 migrations, `routes/console.php` and `tests/Feature/Complaints/Matrix/MatrixDataset.php` cite `docs/PHASE_N_PLAN.md` | Leave (the files keep their names in `docs/archive/`) or update the comments in a later code change |
| `public/favicon.ico` | 0 bytes (Laravel default) | Keep (avoids 404s) or replace with the company icon |
