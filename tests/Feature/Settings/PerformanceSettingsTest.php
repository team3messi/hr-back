<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lets Administration change the evaluation deadline and the month-end alert time', function () {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));

    $this->patchJson('/api/v1/settings', ['performance_deadline_working_days' => 4, 'performance_alert_time' => '11:30'])
        ->assertOk()
        ->assertJsonPath('data.performance_deadline_working_days', 4)
        ->assertJsonPath('data.performance_alert_time', '11:30');
});

it('validates the performance settings', function (array $payload, string $field) {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));

    $this->patchJson('/api/v1/settings', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'zero days' => [['performance_deadline_working_days' => 0], 'performance_deadline_working_days'],
    'too many days' => [['performance_deadline_working_days' => 11], 'performance_deadline_working_days'],
    'bad time' => [['performance_alert_time' => '25:00'], 'performance_alert_time'],
    'bad reminder time' => [['performance_reminder_time' => '9am'], 'performance_reminder_time'],
    'bad escalation time' => [['performance_escalation_time' => '24:30'], 'performance_escalation_time'],
    'comment window 0' => [['performance_comment_window_working_days' => 0], 'performance_comment_window_working_days'],
    'ack reminder 31' => [['performance_acknowledgment_reminder_working_days' => 31], 'performance_acknowledgment_reminder_working_days'],
    'circular interval text' => [['circular_reminder_interval_working_days' => 'two'], 'circular_reminder_interval_working_days'],
    'renewal window 0' => [['contract_renewal_inform_working_days' => 0], 'contract_renewal_inform_working_days'],
]);

it('refuses the performance settings without performance.manage or settings.manage', function () {
    Sanctum::actingAs(tap(User::factory()->create())->givePermissionTo('attendance.manage'));

    foreach (['performance_deadline_working_days' => 4, 'performance_reminder_time' => '08:00', 'performance_escalation_time' => '08:00',
        'performance_comment_window_working_days' => 4, 'performance_acknowledgment_reminder_working_days' => 4] as $key => $value) {
        $this->patchJson('/api/v1/settings', [$key => $value])->assertForbidden();
    }
});

it('saves the Phase 9 timings (V14) for HR, and lets the module owners edit their own keys only', function () {
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));

    $this->patchJson('/api/v1/settings', [
        'performance_reminder_time' => '08:15',
        'performance_escalation_time' => '11:00',
        'performance_comment_window_working_days' => 7,
        'performance_acknowledgment_reminder_working_days' => 3,
        'circular_reminder_interval_working_days' => 4,
        'contract_renewal_inform_working_days' => 5,
    ])->assertOk()
        ->assertJsonPath('data.performance_reminder_time', '08:15')
        ->assertJsonPath('data.performance_escalation_time', '11:00')
        ->assertJsonPath('data.performance_comment_window_working_days', 7)
        ->assertJsonPath('data.performance_acknowledgment_reminder_working_days', 3)
        ->assertJsonPath('data.circular_reminder_interval_working_days', 4)
        ->assertJsonPath('data.contract_renewal_inform_working_days', 5);

    // circulars.publish_org alone: the circular interval, not the renewal window.
    Sanctum::actingAs(tap(User::factory()->create())->givePermissionTo('circulars.publish_org'));
    $this->patchJson('/api/v1/settings', ['circular_reminder_interval_working_days' => 3])->assertOk();
    $this->patchJson('/api/v1/settings', ['contract_renewal_inform_working_days' => 3])->assertForbidden();

    Sanctum::actingAs(tap(User::factory()->create())->givePermissionTo('contracts.renewals.manage'));
    $this->patchJson('/api/v1/settings', ['contract_renewal_inform_working_days' => 3])->assertOk();
    $this->patchJson('/api/v1/settings', ['circular_reminder_interval_working_days' => 2])->assertForbidden();
});
