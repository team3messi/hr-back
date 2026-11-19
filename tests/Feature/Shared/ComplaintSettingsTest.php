<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Services\Settings;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->administration = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'administration']);
    $this->director = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
});

it('defaults to no escalation director and 10 working days', function () {
    expect(app(Settings::class)->get('complaints_escalation_user_id'))->toBeNull()
        ->and(app(Settings::class)->get('complaints_overdue_working_days'))->toBe(10);
});

it('lets the administration role set the director and the overdue days', function () {
    Sanctum::actingAs($this->administration);

    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $this->director->id, 'complaints_overdue_working_days' => 7])
        ->assertOk()
        ->assertJsonPath('data.complaints_escalation_user_id', $this->director->id)
        ->assertJsonPath('data.complaints_overdue_working_days', 7);

    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => null])->assertOk()
        ->assertJsonPath('data.complaints_escalation_user_id', null);
});

it('never lets a system admin change the complaint settings (it could appoint itself)', function () {
    $admin = tap(User::factory()->create())->assignRole('system_admin');
    Sanctum::actingAs($admin);

    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $admin->id])->assertForbidden();
    $this->patchJson('/api/v1/settings', ['complaints_overdue_working_days' => 5])->assertForbidden();
    $this->patchJson('/api/v1/settings', ['weekend_days' => [5], 'complaints_overdue_working_days' => 5])->assertForbidden();

    expect(app(Settings::class)->get('complaints_escalation_user_id'))->toBeNull();
});

it('requires the director to be an active hr or administration user', function () {
    Sanctum::actingAs($this->administration);
    $plain = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    $inactive = tap(User::factory()->forEmployee()->inactive()->create())->assignRole(['employee', 'hr']);

    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $plain->id])
        ->assertUnprocessable()->assertJsonValidationErrors('complaints_escalation_user_id');
    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $inactive->id])
        ->assertUnprocessable()->assertJsonValidationErrors('complaints_escalation_user_id');
    $this->patchJson('/api/v1/settings', ['complaints_overdue_working_days' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('complaints_overdue_working_days');
    $this->patchJson('/api/v1/settings', ['complaints_overdue_working_days' => 61])
        ->assertUnprocessable()->assertJsonValidationErrors('complaints_overdue_working_days');
});
