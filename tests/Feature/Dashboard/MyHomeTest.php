<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

/*
| V45: GET me/home — the employee's own home in one call; each part is its own endpoint's `data` for the same user.
*/

beforeEach(function () {
    $this->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class]);
    $this->travelTo('2026-11-28 10:00:00');
});

it('gives a plain employee their own parts, each list with its full count', function () {
    $me = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($me);

    $response = $this->getJson('/api/v1/me/home')->assertOk();

    expect(array_keys($response->json('data')))->toContain(
        'profile', 'leave_balances', 'attendance_month', 'schedule', 'evaluations', 'warnings',
        'thank_you_letters', 'circulars', 'circulars_pending', 'memos', 'leave_requests', 'unread_notifications',
    )
        ->not->toContain('complaints')
        ->and($response->json('data.profile.id'))->toBe($me->employee_id)
        ->and($response->json('data.attendance_month.month'))->toBe(11)
        ->and($response->json('meta.totals.warnings'))->toBe(0);
});

it('answers what each part answers for this user: someone else\'s data never shows up', function () {
    $me = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    $other = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($me);

    $body = (string) $this->getJson('/api/v1/me/home')->assertOk()->getContent();

    expect($body)->not->toContain($other->employee_id);
});

it('is 404 for an account without an employee record', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $this->getJson('/api/v1/me/home')->assertNotFound();
});

it('requires authentication', function () {
    $this->getJson('/api/v1/me/home')->assertUnauthorized();
});
