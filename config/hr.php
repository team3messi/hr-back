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

];
