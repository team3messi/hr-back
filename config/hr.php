<?php

/*
|--------------------------------------------------------------------------
| HR system configuration
|--------------------------------------------------------------------------
*/

return [

    /*
    | Default values for system settings (editable at runtime by system_admin and
    | administration via the settings API). The database value wins when present.
    */
    'settings' => [
        // Carbon day numbers: 0 = Sunday ... 5 = Friday, 6 = Saturday.
        'weekend_days' => [5],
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

    // Language used when a request has no (supported) Accept-Language header. Read from env, not from
    // config('app.locale'), because App::setLocale() overwrites that value for the rest of the process.
    'default_locale' => env('APP_LOCALE', 'ar'),

    /*
    | The React app (hr-front). Used to build links in emails, e.g. the password-reset link:
    | {frontend_url}{password_reset_path}?token=...&email=...
    */
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'password_reset_path' => env('FRONTEND_PASSWORD_RESET_PATH', '/reset-password'),

];
