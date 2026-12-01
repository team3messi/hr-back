# Deployment and operations

How to install hr-back on a server and keep it healthy. The configuration template is the root
[`.env.example`](../.env.example); every production value is noted there inline. The mandatory pre-launch security
checklist is the "Pre-launch checklist" in [`SECURITY.md`](SECURITY.md). A step-by-step handoff in Arabic, including how
to create the first HR member and CEO and how accounts are given out afterwards, is [`DEPLOY_HANDOFF.md`](DEPLOY_HANDOFF.md).

## 1. Decisions before the server exists

- The API host (e.g. `hr-api.<domain>`) and the frontend host on the **same registrable domain** (e.g.
  `hr.<domain>`): the refresh cookie is `SameSite=Strict`, so the browser sends it only within one site.
- The TLS terminator (nginx itself or a load balancer in front of it).
- The SMTP provider (password-reset links and every notification email depend on it).
- The backup target (encrypted, off-site).
- Who holds the offline copies of `APP_KEY` and the complaints key.
- The fingerprint device connection (decided and tested last, before go-live; see section 11).

## 2. Critical secrets

| Secret | What depends on it | Rule |
|---|---|---|
| `HR_COMPLAINTS_KEY` (or the file in `HR_COMPLAINTS_KEY_FILE`) | Encrypts every complaint's content, messages, attachment names and attachment files | **Losing or changing it makes every complaint permanently unreadable.** It must differ from `APP_KEY`. Keep it outside `.env` and outside the application directory in production; back it up offline. There is no rotation mechanism: never change it. |
| `APP_KEY` | Laravel encryption (cookies, encrypted columns), signed links, the opaque complaint references in the access-log oversight | Store offline. To rotate, move the old key into `APP_PREVIOUS_KEYS` (comma-separated) and never remove it from there. |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | Web Push subscriptions | Generate once per environment; changing them invalidates every browser subscription. |
| `DB_PASSWORD`, `MAIL_PASSWORD` | Database, mail | Strong, unique, rotated with the provider. |

`.env` is `chmod 600`, owned by the deploy user, never committed.

Generate the keys:

```bash
php artisan key:generate --show                                                # APP_KEY
php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'             # complaints key
php -r 'require "vendor/autoload.php"; print_r(Minishlink\WebPush\VAPID::createVapidKeys());'   # VAPID pair
```

## 3. Server requirements

- Ubuntu LTS (or similar), PHP 8.5 FPM and CLI, Composer 2, nginx, systemd (or supervisor).
- PHP extensions: `pdo_pgsql`, `bcmath`, `mbstring`, `intl`, `gd`, `zip`, `xml` (`dom`, `xmlreader`, `libxml`),
  `curl`, `fileinfo`, `openssl`, `ctype`, `tokenizer`, `opcache`; `gmp` recommended (faster Web Push encryption).
- PostgreSQL 18 (managed, or local with a strong password), time zone Asia/Baghdad.
- Firewall: 443 open; 80 open only for ACME and, if the fingerprint device is HTTP-only, `/iclock/*`; the database
  port closed to the internet.

## 4. Install

1. **Database:** create the role `hr` (strong password) and the database `hr` owned by it.
2. **Code:**

   ```bash
   git clone <repository> /srv/hr-back && cd /srv/hr-back     # the main branch
   composer install --no-dev --optimize-autoloader
   ```

3. **`.env`:** copy `.env.example`, set every value marked "production" (section 5), `chmod 600 .env`.
4. **Keys:** `php artisan key:generate`, then store `APP_KEY` offline immediately. Install the complaints key file
   (`/etc/hr/complaints.key`, owner root, group www-data, `chmod 440`) and back it up offline with `APP_KEY`.
5. **Migrate and seed (production seeders only):**

   ```bash
   php artisan migrate --force
   php artisan db:seed --force
   php artisan identity:sync-role-defaults
   ```

   With `APP_ENV=production`, `db:seed` runs only the production-safe seeders: roles and permissions, the default
   work schedule, leave types and approval defaults, system content (evaluation criteria, system document types, one
   letter template per kind) and the first system administrator. They are idempotent and never overwrite later edits.
6. **First system administrator:** created by `db:seed` from `HR_ADMIN_NAME`, `HR_ADMIN_EMAIL` and
   `HR_ADMIN_PASSWORD` (an initial password). Sign in and change it at once (there is no forced change, V36); then remove
   `HR_ADMIN_PASSWORD` from `.env`.
<<<<<<< Updated upstream
7. **First HR member (V52):** the system admin cannot create employees, so create the first HR member on the server:
   `php artisan identity:create-first-hr --name="<full name in Arabic>" --email=<email> --gender=<male|female>`
   (optional: `--name-en`, `--department-code` (default `HR`), `--department`, `--job-title`, `--hire-date`). It
   creates the department and job title when missing, the employee and an account with the `hr` role, and prints a
   one-time password once. It runs only while no account holds `hr`; audited. HR then adds the employees in the app.
=======
7. **First HR member:** nobody can add employees before an HR member exists, so the first one is created once from
   the server (`CreateEmployee` in tinker, then `identity:grant-role <email> hr`); see `DEPLOY_HANDOFF.md` §7.2.
>>>>>>> Stashed changes
   **First CEO:** `php artisan identity:grant-role <email> ceo` (an account linked to an employee record). The CEO
   then grants the other protected roles in the app (decision V6). `identity:revoke-role` moves a seat later.
8. **File permissions:** `chown -R www-data: storage bootstrap/cache` and `chmod -R ug+rwX` on both (this includes
   `storage/app/private` and `storage/app/mpdf-tmp`). Do not run `storage:link`: every file is private.
9. **Caches:**

   ```bash
   php artisan optimize        # config, events, routes, views
   php artisan about           # must show Environment = production, Debug = OFF
   ```

10. **Check:** `php artisan hr:production-check` must pass (section 9) before traffic is switched.

## 5. Production configuration

All variables with comments are in [`.env.example`](../.env.example). The ones that must be set for production:

| Group | Variables |
|---|---|
| Application | `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://hr-api.<domain>`, `APP_TIMEZONE=Asia/Baghdad`, `APP_LOCALE=ar`, `APP_FALLBACK_LOCALE=ar`, `HR_API_DEFAULT_LOCALE=en` |
| Keys | `APP_KEY`, `APP_PREVIOUS_KEYS` (only after a rotation), `HR_COMPLAINTS_KEY_FILE=/etc/hr/complaints.key` (or `HR_COMPLAINTS_KEY` injected by the host's secret store) |
| Database | `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_TIMEZONE=Asia/Baghdad` (always equal to `APP_TIMEZONE`), `DB_SSLMODE` for a managed database |
| Drivers | `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `FILESYSTEM_DISK=local` |
| Logs | `LOG_CHANNEL=stack`, `LOG_STACK=daily`, `LOG_LEVEL=warning`, `LOG_DAILY_DAYS=30` |
| Email on/off | `MAIL_ENABLED=false` (the default; decision V37): no email is sent, in-app notifications still go out, password reset by email is off (users contact HR), and the production check does not require a mail server. To turn email on later: set the `MAIL_*` values below and `MAIL_ENABLED=true`, then `php artisan config:cache` and restart the queue worker. |
| Mail (only with `MAIL_ENABLED=true`) | `MAIL_MAILER=smtp` (never `log`: it would write password-reset links into the logs), `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` |
| Frontend and cookies | `FRONTEND_URL=https://hr.<domain>`, `CORS_ALLOWED_ORIGINS=https://hr.<domain>`, `HR_REFRESH_COOKIE_SECURE=true`, `HR_REFRESH_COOKIE_DOMAIN=` (empty = the API host only) |
| Sessions | `HR_ACCESS_TOKEN_MINUTES=15`, `HR_REFRESH_INACTIVITY_DAYS=30`, `HR_REFRESH_ABSOLUTE_DAYS=90` |
| Web Push | `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT=mailto:<it-contact>`; `HR_PUSH_ALLOWED_ENDPOINT_HOSTS` only if a browser push service is missing from the default list |
| Proxy and health | `TRUSTED_PROXIES=<proxy IP or CIDR>` (never `*`), `HEALTH_SCHEDULER_MAX_MINUTES=5` |
| Exports | `HR_EXPORTS_JSON_MAX_ROWS=10000` |
| Device | `HR_DEVICE_PUSH_ENABLED=false` until the device connection is tested |
| First admin | `HR_ADMIN_NAME`, `HR_ADMIN_EMAIL`, `HR_ADMIN_PASSWORD` (remove the password after the first sign-in) |
| API docs | nothing to set: the documentation routes answer 403 whenever `APP_ENV=production` |

Weekend days, holidays, grace periods, reminder times and import limits are **system settings** edited in the app,
not environment variables.

## 6. Web server

- HTTPS only (Let's Encrypt or the load balancer's certificate), HSTS, HTTP redirected to HTTPS (except `/iclock/*`
  for an HTTP-only device).
- The frontend and the API on the same site (section 1). The refresh cookie is `Secure`, `HttpOnly`,
  `SameSite=Strict`, `Path=/api/v1/auth`.
- Pass `X-Forwarded-For` / `X-Forwarded-Proto` only from the trusted proxy, and list that proxy in `TRUSTED_PROXIES`;
  otherwise rate limits, the audit log and the device allow-list see the proxy's address.

Reference nginx server block:

```nginx
server {
    listen 443 ssl http2;
    server_name hr-api.example.com;
    root /srv/hr-back/public;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/hr-api.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/hr-api.example.com/privkey.pem;
    # The API itself sends nosniff, Referrer-Policy and X-Frame-Options; the proxy adds HSTS.
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    client_max_body_size 12m;            # attachments are 10 MB

    location ~ /\.(?!well-known) { deny all; }
    location ^~ /storage/ { deny all; }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
    }
}
```

## 7. Queue worker

The queue carries emails, notifications, queued exports and large imports. Run one worker under systemd:

```ini
# /etc/systemd/system/hr-queue.service
[Unit]
Description=hr-back queue worker
After=network.target postgresql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/srv/hr-back
ExecStart=/usr/bin/php artisan queue:work database --tries=3 --backoff=60 --max-time=3600 --sleep=3
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

`systemctl enable --now hr-queue`. With supervisor instead:

```ini
[program:hr-queue]
command=/usr/bin/php /srv/hr-back/artisan queue:work database --tries=3 --backoff=60 --max-time=3600 --sleep=3
directory=/srv/hr-back
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/var/log/hr-queue.log
```

Run `php artisan queue:restart` on every deploy so the worker loads the new code.

## 8. Scheduler

One cron entry runs every scheduled job:

```cron
* * * * * www-data cd /srv/hr-back && php artisan schedule:run >> /dev/null 2>&1
```

Every job is idempotent, catches up missed runs where it matters, and holds a lock slightly longer than its worst run
time so a crash never blocks it for long. Times are Asia/Baghdad. `php artisan schedule:list` shows them all.

| Command | When | What it does |
|---|---|---|
| scheduler heartbeat | every minute | Records the last run for `/up` (`HEALTH_SCHEDULER_MAX_MINUTES`) |
| `queue:prune-failed --hours=720` | daily 00:00 | Deletes failed jobs older than 30 days |
| `model:prune` (refresh tokens) | daily 00:00 | Deletes refresh tokens unused for 30 days |
| `sanctum:prune-expired --hours=24` | daily 00:00 | Deletes expired access tokens |
| `workflow:process-deadlines` | every 15 minutes | Approval reminders and escalations (LV-R17, WF-D11) |
| `leave:accrue-monthly` | 1st of the month, 00:10 | Monthly leave accrual |
| `leave:grant-yearly` | daily 00:20 | Posts the current year's leave grants (sick leave), new hires included |
| `performance:open-cycle` | daily 00:30 | Opens last month's evaluation cycle on the 1st; catches up |
| `leave:carry-over` | 1 January, 00:30 | Carries unused leave into the next year (in full since V48, up to the type's cap) |
| `leave:complete` | daily 00:40 | Marks approved leave whose last day has passed as completed |
| `warnings:response-deadlines` | daily 00:45 | Moves warning cases whose 3-working-day response window ended to "awaiting proposal" and notifies HR |
| `performance:year-end-summary` | daily 02:00 | Year summaries in January, after December's escalation day |
| `recruitment:purge` | daily 03:30 | Deletes personal data of candidates rejected more than 6 months ago (REC-R7) |
| `contracts:renewal-alerts` | daily 06:00 | Opens renewal cases 30 days before a contract ends; reminders |
| `custody:process-counts` | daily 07:00 | Opens due inventory counts of shared custody, reminders, overdue alerts |
| `circulars:ack-reminders` | daily 08:00 | Circular acknowledgment reminders |
| `clearance:remind` | daily 08:15 | Reminds HR of incomplete clearances |
| `correspondence:remind` | daily 08:30 | Due-date reminders and overdue notices for correspondence |
| `store:handover-reminders` | daily 09:00 | Receivers of handovers unacknowledged after 2 days (once a day each) |
| `attendance:finalize-days` | hourly at :50 | Finalises the last 3 days whose punch window has closed; absence / incomplete-day notices |
| `complaints:process-overdue` | hourly | Escalates overdue normal / confidential complaints to the HR escalation user (never the CEO); reminds very confidential handlers |
| `performance:month-end-alert` | every 15 minutes | Acts once on the last working day, from the alert time setting |
| `performance:remind` | every 15 minutes | Working-day reminders from `performance_reminder_time` (V14) |
| `performance:escalate` | every 15 minutes | One escalation and the Late flag, from `performance_escalation_time` |
| `exports:expire` | every 15 minutes | Deletes export files after 24 h; fails exports stuck `running` over 30 minutes |
| `store:imports-prune` | every 5 minutes | Expires store import previews and deletes their files |
| `hr:imports-prune` | every 5 minutes | Expires HR import previews and deletes their files and rows |

## 9. Production check

```bash
php artisan hr:production-check
```

Exits non-zero and names the variable to fix for each failed check; it never prints a secret. It checks: `APP_ENV`
is exactly `production`; debug is off; the mailer (followed through failover / round-robin chains) delivers mail; a
dedicated complaints key is configured and differs from `APP_KEY`; files are served from the private disk; the refresh
cookie is `Secure` (`HR_REFRESH_COOKIE_SECURE=true`); `FRONTEND_URL` and every `CORS_ALLOWED_ORIGINS` entry use
`https://`; no active account uses a known default password. Run it after every configuration
change.

## 10. Mail, file storage, backups

**Running without email (`MAIL_ENABLED=false`, decision V37).** Nothing is sent or queued by email and no mail failure
can affect a request. Password resets: an ordinary account is reset by HR through the two-person request in the app (HR
asks, the CEO or the Deputy approves, a one-time password is shown once); a sensitive account (HR, CEO, Deputy, system
administrator) by the operator on the server: `php artisan identity:reset-password {email}` prints a one-time password
once, signs the account out everywhere and is audited. An email address changed by HR applies at once (audited; the
account is signed out). **Who may reset a password with email off.** Nobody resets their own account. In the app
(`POST users/{id}/temporary-password`), the CEO's account is reset by the Deputy CEO, the Deputy's by the CEO, HR and
system-administrator accounts by the CEO or the Deputy, other employees by HR, and accounts without an employee record by
the system administrator. A brand-new ordinary account (never signed in, password issued by the system) gets a one-time
password at once; a used ordinary account goes through a two-person request (an active CEO or Deputy who is neither the
requester nor the holder approves; the one-time password is shown only in the approval answer). Sensitive accounts (HR,
CEO, Deputy, system administrator) are never reset in the app: the operator runs `php artisan identity:reset-password
{email}` on the server. Every reset signs the account out everywhere, tells the holder in the app and is audited.
**Turning email on** later: configure the `MAIL_*` settings (section 5), set
`MAIL_ENABLED=true`, run `php artisan config:cache`, restart the queue worker, and run `php artisan hr:production-check`
(it then requires a delivering mailer).


**Mail (when `MAIL_ENABLED=true`).** SMTP with TLS. Every user with an email then also receives notifications by email
in their own language, and password resets and email-change confirmations go by email. Send a password reset as a
smoke test and check it is not in the log.

**Files.** Everything is on the private disk under `storage/app/private`: employee documents, contract files,
attachments, photos, complaint files (encrypted), letters and certificates, imports, exports. Files are only served
through 5-minute signed links. Export files (`storage/app/private/exports`) are temporary copies deleted after 24 h;
`storage/app/mpdf-tmp` is scratch space.

**Backups.**
- Nightly `pg_dump -Fc hr` and `storage/app/private` (excluding `exports` and `mpdf-tmp`) to encrypted off-site
  storage; keep 30 daily and 12 monthly copies.
- `APP_KEY`, the complaints key and `.env` are kept **separately** from the backups, offline. A backup without the
  complaints key has no readable complaints.
- **Restore drill** before go-live and every quarter: restore into a scratch database and folder, sign in, open an
  employee document, a letter PDF, **a complaint and a complaint attachment** (proves the complaints key).

## 11. Fingerprint device (ZKTeco, ADMS push)

The device endpoint `/iclock/*` is off (404) until `HR_DEVICE_PUSH_ENABLED=true`, which is set only after the
connection method is decided and tested on the real device (no VPN on the router, no relay box, no static IP).

1. Register the device first (`POST /api/v1/attendance/devices`, HR): its **serial number** (device: Menu → System
   Info → Device Info), a name and location, and `allowed_ips` as the connection requires. A new device stays pending
   until a second person approves it; its punches wait in quarantine.
2. On the device (Menu → COMM. → Cloud Server Setting; names vary by model): Server Mode **ADMS**, Enable Domain Name
   **ON**, Server Address = the API host name only, Server Port **443** with HTTPS if supported, otherwise **80**;
   Enable Proxy Server **OFF**.
3. Device date and time = Baghdad local time (the server sends TimeZone=3).
4. Check: `last_seen_at` fills within a minute in `GET /api/v1/attendance/devices` and a test punch appears. Unknown
   fingerprint ids go to the unmatched list for HR; numeric ids ignore leading zeros (`0007` = `7`).

For an HTTP-only model the web server serves `/iclock/*` on port 80 **without redirecting to HTTPS** (devices don't
follow redirects). Behind a proxy, set `TRUSTED_PROXIES`, otherwise the allow-list sees the proxy's address.

## 12. Smoke tests

- `GET /up` returns 200; `GET /docs/swagger` returns **403**.
- Sign-in, refresh and sign-out work from the frontend over HTTPS.
- A password-reset email arrives (and is not in the log).
- A test push reaches a browser.
- `php artisan schedule:list` shows every job in section 8.
- A queued email is processed (`jobs` and `failed_jobs` empty).
- The device check in section 11, once enabled.

## 13. Monitoring

- Uptime check on `/up` (database and, with `HEALTH_SCHEDULER_MAX_MINUTES`, the scheduler heartbeat).
- Alerts on `failed_jobs > 0`, on disk usage of storage and the database, and on `ERROR` in the daily log.
- After the first month, review `pg_stat_statements` for slow queries.

## 14. Upgrades

```bash
cd /srv/hr-back
php artisan down --retry=60
git pull                                           # the release tag or main
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan identity:sync-role-defaults           # every deploy (decision V26)
php artisan optimize
php artisan queue:restart
php artisan up
php artisan hr:production-check
```

- `identity:sync-role-defaults` adds any default permission a role is missing (e.g. after a release that gives HR a
  new right), never removes anything, and never re-adds a permission the CEO or the system admin removed in the app.
  Each addition is audited; sensitive ones are flagged in the output for the CEO. `--dry-run` previews.
- Read `CHANGELOG.md` for one-time steps. The release that introduced decision V29 needs, once:
  `php artisan workflow:reroute-v29` (re-routes open approval steps held by the CEO, the Deputy CEO or an
  out-of-department manager to HR); a second run changes nothing. A database whose complaints were encrypted with
  `APP_KEY` (before the dedicated complaints key) needs, once, after the key is configured:
  `php artisan complaints:reencrypt` (idempotent, audited).
- Take a database backup before every migration.

## 15. Go-live

1. Every item of the pre-launch checklist in `docs/SECURITY.md` is done.
2. `php artisan hr:production-check` passes.
3. `migrate --force`, `db:seed --force`, `identity:sync-role-defaults` done; the system admin has changed the first
   password; `HR_ADMIN_PASSWORD` removed from `.env`; the first CEO granted with `identity:grant-role`.
4. HR loads the existing data with the HR go-live imports (employees, opening leave balances as of the go-live date,
   current contracts; `docs/API.md` section 8) and links unmatched fingerprint ids.
5. After the employee import, run `php artisan performance:open-cycle` once so last month's evaluation forms exist
   immediately (month M is evaluated from the 1st of M+1); otherwise the 00:30 run creates them, and a cycle opened
   before the import is filled on the next run.
6. Maternity eligibility for trainees confirmed with HR / legal (decision I2).
7. The device connection decided and tested on the real device, including offline buffering; only then
   `HR_DEVICE_PUSH_ENABLED=true`.
8. Restore drill done (section 10).
9. Never rotate `APP_KEY`, the complaints key or the VAPID keys without the documented procedure.
