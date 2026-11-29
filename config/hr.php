<?php

/*
|--------------------------------------------------------------------------
| HR system configuration
|--------------------------------------------------------------------------
*/

return [

    /*
    | Default values for system settings (editable at runtime by system_admin and
    | HR via the settings API). The database value wins when present.
    */
    'settings' => [
        // Carbon day numbers: 0 = Sunday ... 5 = Friday, 6 = Saturday.
        'weekend_days' => [5],

        // Attendance (A4, T3, T7)
        'attendance_grace_minutes' => 10,
        'attendance_lateness_warning_minutes' => 60,
        'attendance_correction_window_working_days' => 3,
        // Owner decision 2026-11-20: staying up to this many minutes after the shift end isn't overtime.
        'attendance_overtime_threshold_minutes' => 15,
        // The Administration & HR director who receives overdue normal/confidential complaints (never the CEO).
        'complaints_escalation_user_id' => null,
        'complaints_overdue_working_days' => 10,
        // M9: working days 1–N of the next month to submit evaluations + the report; month-end alert time.
        'performance_deadline_working_days' => 3,
        'performance_alert_time' => '10:00',
        // V14: the remaining timings, editable.
        'performance_reminder_time' => '09:00',            // daily reminders to incomplete departments (working days)
        'performance_escalation_time' => '09:30',          // the escalation on day N+1
        'performance_comment_window_working_days' => 5,    // the employee may comment / object (M3)
        'performance_acknowledgment_reminder_working_days' => 2, // one acknowledgment reminder after (M3)
        'circular_reminder_interval_working_days' => 2,    // circular acknowledgment reminders, every N working days
        'contract_renewal_inform_working_days' => 2,       // HR marks a renewal decision "informed" within (V13)
        // Clearance: HR is reminded of an incomplete clearance every N working days.
        'clearance_reminder_working_days' => 3,
        // Store workbook import (owner 2026-11-23): limits per upload (HR / system admin).
        'store_import_max_mb' => 10,
        'store_import_max_rows' => 10000,
        // Printed documents (clearance certificate, letters, warnings): one shared layout, editable in the settings.
        'print_organization_name' => '',
        'print_header_text' => '',
        'print_footer_text' => '',
        'print_signer_name' => '',
        'print_signer_title' => '',
        'print_show_page_numbers' => true,
        'print_font_size' => 13,
        // tajawal (bundled in resources/fonts) | dejavusans | dejavuserif | freeserif | freesans.
        'print_font_family' => 'tajawal',
        // The logo as a data URI (png / jpeg, max 300 KB) or null.
        'print_logo' => null,
    ],

    /*
    | First system administrator, created by `php artisan db:seed`.
    | The password must be changed at first login.
    */
    'initial_admin' => [
        'name' => env('HR_ADMIN_NAME', 'System Administrator'),
        'email' => env('HR_ADMIN_EMAIL'),
        'password' => env('HR_ADMIN_PASSWORD'),
    ],

    'supported_locales' => ['ar', 'en'],

    // V28: the API answers in English unless the request asks for Arabic (Accept-Language: ar). Independent of
    // APP_LOCALE; read from env, not from config('app.locale'), which App::setLocale() overwrites per request.
    'api_default_locale' => env('HR_API_DEFAULT_LOCALE', 'en'),

    // A RECIPIENT's language when the account has none saved (emails, in-app and push notifications follow
    // users.locale, never the request's: V28). Also the console / queue base language.
    'default_locale' => env('APP_LOCALE', 'ar'),

    /*
    | The React app (hr-front). Used to build links in emails, e.g. the password-reset link:
    | {frontend_url}{password_reset_path}?token=...&email=...
    */
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    /*
    | Email (MAIL_ENABLED). Off by default: no email is queued or sent anywhere (in-app notifications still go out,
    | password resets never rely on an emailed link). Set true together with the MAIL_* settings to turn email on.
    | Read it through Modules\Shared\Services\MailSwitch::enabled().
    */
    'mail' => [
        'enabled' => (bool) env('MAIL_ENABLED', false),
    ],

    /*
    | Authentication (agreed 2026-11-19, replaces Q11's single long-lived token):
    | short-lived Bearer access token + rotating refresh token in an HttpOnly cookie.
    */
    // Go-live (H1): the load balancer / TLS proxy addresses (comma-separated IPs or CIDRs) whose X-Forwarded-* headers
    // are trusted, so request IPs (device allow-list, throttles, audit log) are the real client's. Empty = none.
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    // Go-live (M3): /up also fails when the scheduler hasn't run for this many minutes (0 = don't check).
    'health_scheduler_max_minutes' => (int) env('HEALTH_SCHEDULER_MAX_MINUTES', 0),

    // M10: Web Push (VAPID). Generate keys once per environment; never commit them.
    'push' => [
        'vapid_public_key' => env('VAPID_PUBLIC_KEY'),
        'vapid_private_key' => env('VAPID_PRIVATE_KEY'),
        'vapid_subject' => env('VAPID_SUBJECT', env('APP_URL')),
        // G-30: POST push-subscriptions accepts only endpoints on the browser vendors' push services (HTTPS, port 443).
        // An exact host, or "*." + a suffix (subdomains only). Comma-separated in HR_PUSH_ALLOWED_ENDPOINT_HOSTS.
        'allowed_endpoint_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'HR_PUSH_ALLOWED_ENDPOINT_HOSTS',
            'fcm.googleapis.com,updates.push.services.mozilla.com,*.push.apple.com,*.notify.windows.com,android.googleapis.com',
        ))))),
    ],

    'auth' => [
        'access_token_minutes' => (int) env('HR_ACCESS_TOKEN_MINUTES', 15),
        // Refresh tokens expire after this many days without use (keeps Q12's 30-day inactivity rule).
        'refresh_inactivity_days' => (int) env('HR_REFRESH_INACTIVITY_DAYS', 30),
        // G-35 (owner, 2026-11-22): a session (refresh family) ends this many days after the password login that started
        // it, however often it is used; then the user logs in again.
        'refresh_absolute_days' => (int) env('HR_REFRESH_ABSOLUTE_DAYS', 90),
        // Re-sending a just-rotated refresh token within this window is treated as a harmless race
        // (two tabs refreshing together), not as theft.
        'refresh_reuse_grace_seconds' => (int) env('HR_REFRESH_REUSE_GRACE_SECONDS', 30),
        'refresh_cookie' => [
            'name' => env('HR_REFRESH_COOKIE', 'hr_refresh_token'),
            'path' => '/api/v1/auth',
            'domain' => env('HR_REFRESH_COOKIE_DOMAIN'), // null = API host only
            'secure' => (bool) env('HR_REFRESH_COOKIE_SECURE', true),
            'same_site' => 'strict',
        ],
    ],
    // Owner decision (2026-11-21): the fingerprint device connection is decided before go-live; until then /iclock is
    // OFF (404). Security audit G-46 governs devices once it's on.
    'attendance' => [
        'device_push_enabled' => (bool) env('HR_DEVICE_PUSH_ENABLED', false),
    ],

    // Security audit H-22: complaints are encrypted with a DEDICATED key, never APP_KEY. Provide it at deploy, outside
    // .env and outside the app directory: either the env var HR_COMPLAINTS_KEY ("base64:" + 32 random bytes, cipher
    // app.cipher) injected by the host, or a file path in HR_COMPLAINTS_KEY_FILE. Read lazily at first use. Required in
    // production (php artisan hr:production-check). Back it up OFFLINE; rotation: see docs/DEPLOYMENT.md.
    'complaints' => [
        'key' => env('HR_COMPLAINTS_KEY'),
        'key_file' => env('HR_COMPLAINTS_KEY_FILE'),
    ],

    // Security audit G-41: the frontend page that confirms a new email address (token in the query string).
    'confirm_email_path' => env('HR_CONFIRM_EMAIL_PATH', '/auth/confirm-email'),
    'password_reset_path' => env('FRONTEND_PASSWORD_RESET_PATH', '/reset-password'),

    // V31: a JSON list export returns every matching row directly, up to this many (above it: 422, narrow the filters).
    'exports' => [
        'json_max_rows' => (int) env('HR_EXPORTS_JSON_MAX_ROWS', 10000),
    ],

];
