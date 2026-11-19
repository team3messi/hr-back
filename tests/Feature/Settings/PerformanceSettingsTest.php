<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lets Administration change the evaluation deadline and the month-end alert time', function () {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'administration']));

    $this->patchJson('/api/v1/settings', ['performance_deadline_working_days' => 4, 'performance_alert_time' => '11:30'])
        ->assertOk()
        ->assertJsonPath('data.performance_deadline_working_days', 4)
        ->assertJsonPath('data.performance_alert_time', '11:30');
});

it('validates the performance settings', function (array $payload, string $field) {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'administration']));

    $this->patchJson('/api/v1/settings', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'zero days' => [['performance_deadline_working_days' => 0], 'performance_deadline_working_days'],
    'too many days' => [['performance_deadline_working_days' => 11], 'performance_deadline_working_days'],
    'bad time' => [['performance_alert_time' => '25:00'], 'performance_alert_time'],
]);

it('refuses the performance settings to HR', function () {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));

    $this->patchJson('/api/v1/settings', ['performance_deadline_working_days' => 4])->assertForbidden();
});
