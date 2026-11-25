# Deployment and Operations

How to put hr-back on a cloud server and keep it healthy. Start from **`.env.production.example`** (never copy
`.env.example`, which has development defaults: debug on, public API docs, emails written to the log).

## Critical secrets

- **`APP_KEY`** encrypts complaint content and complaint files. **Losing or changing it makes every complaint
  permanently unreadable.** Store it offline (password manager / sealed envelope) with the CEO and the system admin,
  separately from the backups. To rotate it: put the old key in `APP_PREVIOUS_KEYS` (comma-separated) and **never remove
  it**.
- **VAPID keys** (Web Push): generate once per environment and never change them (it invalidates every browser
  subscription).
- `.env` is `chmod 600`, owned by the deploy user, never committed.

## Step by step

**0. Decisions before the server exists** (the fingerprint device connection is decided last, before go-live: no VPN, relay box or static IP; see `security/audit-2026-11.md` §7 #14): API host (`hr-api.<domain>`) and front host (same registrable domain, because the refresh cookie is SameSite=Strict), the TLS terminator, the SMTP provider, the backup target, and who holds the APP_KEY copy.

**1. Server**
- Ubuntu LTS (or similar) with PHP 8.5 FPM (extensions: pgsql, mbstring, intl, gd, bcmath, gmp or bcmath for web-push, openssl, zip) and PostgreSQL 18 (managed, or local with a strong password).
- nginx; Composer 2; systemd or supervisor.
- Firewall: 443 open; 80 open only for ACME and, if the ZKTeco model is HTTP-only, `/iclock/*`; the DB port closed to the internet.

**2. Database:** create role `hr` (strong password) and database `hr`, owned by `hr`; timezone Asia/Baghdad.

**3. Code:** `git clone` (main) → `composer install --no-dev --optimize-autoloader`.

**4. `.env` (production)**
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://hr-api.<domain>`, `APP_TIMEZONE=Asia/Baghdad`, `APP_LOCALE=ar`.
- `php artisan key:generate`, then **store APP_KEY offline immediately (H2)**.
- `DB_*` (with `DB_TIMEZONE=Asia/Baghdad`); `QUEUE_CONNECTION=database`; `CACHE_STORE=database`; `SESSION_DRIVER=database`; `SESSION_SECURE_COOKIE=true`.
- `LOG_CHANNEL=stack`, `LOG_STACK=daily`, `LOG_LEVEL=warning`, `LOG_DAILY_DAYS=30`.
- `MAIL_MAILER=smtp` plus host, port, user, password, scheme and `MAIL_FROM_*` (never `log`).
- `FRONTEND_URL=https://hr.<domain>`, `CORS_ALLOWED_ORIGINS=https://hr.<domain>`, `HR_REFRESH_COOKIE_SECURE=true`, `HR_REFRESH_COOKIE_DOMAIN=` (empty = the API host).
- `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` (generate once, L6), `VAPID_SUBJECT=mailto:...`.
- `HR_ADMIN_NAME` / `HR_ADMIN_EMAIL` / `HR_ADMIN_PASSWORD` (a temporary password, changed at first login, then removed from .env).
- `TRUSTED_PROXIES=<proxy CIDR>` (never `*`) and `HEALTH_SCHEDULER_MAX_MINUTES=5`.
- `chmod 600 .env`, owned by the deploy user.

**5. Migrate and seed:** `php artisan migrate --force` → `php artisan db:seed --force` (roles, permissions, schedule, criteria, document types, first system admin).

**5b. Role defaults:** `php artisan identity:sync-role-defaults` (decision V26) on every deploy, after `migrate`. It
adds any default permission a role is missing (for example after a release that gives HR a new right), never removes
anything, and never re-adds a permission the CEO or the system admin removed in the app. Each addition is audit-logged;
sensitive ones are flagged in the output for the CEO. Use `--dry-run` to preview. Removals made before this command
existed are unknown, so its first run re-adds them: review its output once.

**6. Permissions:** `chown -R www-data: storage bootstrap/cache` with `chmod -R ug+rwX` (this includes storage/app/private and storage/app/mpdf-tmp). Do NOT run `storage:link` unless something needs the public disk.

**7. Optimize:** `php artisan config:cache route:cache event:cache view:cache` (re-run on every deploy). `php artisan about` must show Environment = production and Debug = OFF.

**8. nginx**
- TLS (Let's Encrypt), HSTS, root = `public/`, `client_max_body_size 12m` (attachments are 10 MB).
- Deny access to dotfiles and `storage/`.
- `/iclock/*`: served on 80 without an https redirect if the device can't do HTTPS.
- Pass X-Forwarded-For only from the trusted proxy.

**9. Background processes**
- cron: `* * * * * www-data php /srv/hr-back/artisan schedule:run >> /dev/null 2>&1`.
- systemd `hr-queue.service`: `php artisan queue:work database --tries=3 --backoff=60 --max-time=3600 --sleep=3`, `Restart=always`.
- Deploy hook: `php artisan queue:restart`.
- **Exports** run on the same queue worker; `exports:expire` (every 15 min, in the scheduler) deletes files
  after 24 h and fails exports stuck `running` over 30 min. Export files live in `storage/app/private/exports` (include
  in the private-disk permissions, exclude from the nightly backup: they are throw-away copies).
- Also set `HR_REFRESH_ABSOLUTE_DAYS` (90: session lifetime from the password login) and, only if a browser
  push service is missing, `HR_PUSH_ALLOWED_ENDPOINT_HOSTS` (comma list; default = FCM, Mozilla, Apple, Windows).

**10. Backups (M5, H2)**
- nightly `pg_dump -Fc hr` plus `storage/app/private` (exclude mpdf-tmp) → encrypted off-site storage; keep 30 daily + 12 monthly.
- APP_KEY and .env kept separately (offline).
- **Restore drill** before go-live and quarterly: restore into a scratch DB and folder, log in, open an employee document, a letter PDF, **a complaint and a complaint attachment** (proves APP_KEY).

**11. Smoke tests:**
- `GET /up` returns 200; `GET /docs/swagger` returns **403**; login, refresh and logout work from hr-front over https;
- a password-reset email arrives (and is NOT in the log);
- a test push reaches a browser;
- register the ZKTeco device (serial plus office IP): `last_seen_at` fills within a minute and a test punch appears;
- `php artisan schedule:list` shows all its entries (incl. `exports:expire`, `store:imports-prune`, `hr:imports-prune`, `correspondence:remind`, `recruitment:purge`);
- a queued email is processed (`jobs` empty, `failed_jobs` empty).

**12. Monitoring**
- uptime check on `/up` (it checks the database and, with `HEALTH_SCHEDULER_MAX_MINUTES`, the scheduler heartbeat);
- an alert on `failed_jobs > 0`, on disk usage of storage and the DB, and on the daily log for ERROR;
- after one month, review `pg_stat_statements` for slow queries (M4).

**13. Go-live data:** HR enters opening leave balances (D9), links unmatched fingerprint IDs, the system admin changes the first password, the first CEO is created on the server (`php artisan identity:grant-role <email> ceo`); the CEO then grants the other sensitive roles, and the I2 maternity check is done with HR/legal. After the go-live employee import, run `php artisan performance:open-cycle` once so last month's evaluation forms exist at once (M1: month M is evaluated from the 1st of M+1); otherwise the 00:30 run does it, and a cycle opened before the import (with no forms) is filled on the next run.

**14. After go-live:** remove `HR_ADMIN_PASSWORD` from .env. Rotate nothing (APP_KEY, VAPID) without the documented procedure (APP_PREVIOUS_KEYS; re-subscription for VAPID).

## Fingerprint device (ZKTeco, ADMS push)

1. Register the device first (`POST /api/v1/attendance/devices`, system admin or HR): its **serial number** (device:
   Menu → System Info → Device Info), a name / location, and `allowed_ips` as the chosen connection method requires.
   A new device stays pending until a second person approves it.
2. On the device (Menu → COMM. → Cloud Server Setting; names vary by model): Server Mode **ADMS**, Enable Domain Name
   **ON**, Server Address = the API host name only (e.g. `hr-api.<company-domain>`), Server Port **443** with HTTPS on
   if supported, otherwise **80**; Enable Proxy Server **OFF**.
3. Device date and time = Baghdad local time (the server sends TimeZone=3).
4. Check: `last_seen_at` fills within a minute in `GET /api/v1/attendance/devices` and punches appear. Unknown
   fingerprint IDs go to the unmatched list for HR; numeric IDs ignore leading zeros (`0007` = `7`).

For an HTTP-only model, the proxy serves `/iclock/*` on port 80 **without redirecting to https** (devices don't follow
redirects). Behind a proxy, set `TRUSTED_PROXIES`, otherwise the device allow-list sees the proxy's address.

## Go-live checklist

- [ ] Every item of the pre-launch security checklist (`security/audit-2026-11.md` §7) is done.
- [ ] `php artisan hr:production-check` passes (debug off, real mail, dedicated complaints key, private files, no demo
      accounts, no default passwords, no unguarded demo seeder).
- [ ] The device connection is decided and tested on the real iFace950 Plus (no VPN on the router, no relay box, no
      static IP), including offline buffering; only then `HR_DEVICE_PUSH_ENABLED=true`.
- [ ] `HR_ADMIN_EMAIL` / `HR_ADMIN_PASSWORD` set; `php artisan migrate --force && php artisan db:seed --force`.
- [ ] HR enters opening leave balances (D9) and links unmatched fingerprint IDs.
- [ ] Maternity eligibility for trainees confirmed with HR / legal (I2).
- [ ] Restore drill done (step 10).

