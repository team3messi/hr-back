<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-14 scope: reset / change-password / refresh limits). Target area:
 * tests/Security/Identity/.
 * routes.php:27-31: POST /auth/change-password has NO throttle (only auth:sanctum, not even account.usable), and
 * ChangePasswordRequest.php:16 validates `current_password` → an unlimited password-guessing oracle for anyone holding
 * a 15-min access token (XSS, a shared PC): login is limited to 5/min per (login, IP) and 30/min per IP, this is not.
 * Safe: repeated wrong current passwords end in 429.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 2).'/Feature/Employees/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('G-14 bypass: guessing the current password through change-password is throttled', function () {
    Sanctum::actingAs(userWithRoles());
    $statuses = [];
    for ($i = 0; $i < 40; $i++) {
        $statuses[] = $this->postJson('/api/v1/auth/change-password', [
            'current_password' => "guess-{$i}", 'password' => 'N3w-Secret-Pass!2026', 'password_confirmation' => 'N3w-Secret-Pass!2026',
        ])->status();
    }
    expect($statuses)->toContain(429);
});
