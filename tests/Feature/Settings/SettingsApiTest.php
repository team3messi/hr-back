<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('shows the settings to system_admin and HR', function (string $role) {
    Sanctum::actingAs(tap($role === 'system_admin' ? User::factory()->create() : User::factory()->forEmployee()->create())->assignRole(array_unique([$role, ...($role === 'system_admin' ? [] : ['employee'])])));

    $this->getJson('/api/v1/settings')->assertOk()->assertExactJson(['data' => [
        'weekend_days' => [5],
        'attendance_grace_minutes' => 10,
        'attendance_lateness_warning_minutes' => 60,
        'attendance_correction_window_working_days' => 3,
        'attendance_overtime_threshold_minutes' => 15,
        'complaints_escalation_user_id' => null,
        'complaints_overdue_working_days' => 10,
        'performance_deadline_working_days' => 3,
        'performance_alert_time' => '10:00',
        'performance_reminder_time' => '09:00',
        'performance_escalation_time' => '09:30',
        'performance_comment_window_working_days' => 5,
        'performance_acknowledgment_reminder_working_days' => 2,
        'circular_reminder_interval_working_days' => 2,
        'contract_renewal_inform_working_days' => 2,
        'clearance_reminder_working_days' => 3,
        'store_import_max_mb' => 10,
        'store_import_max_rows' => 10000,
        'print_organization_name' => '',
        'print_header_text' => '',
        'print_footer_text' => '',
        'print_signer_name' => '',
        'print_signer_title' => '',
        'print_show_page_numbers' => true,
        'print_font_size' => 13,
        'print_font_family' => 'tajawal',
        'print_logo' => null,
    ]]);
})->with(['system_admin', 'hr']);

it('updates the weekend days (sorted) and audit-logs the change', function (string $role) {
    $actor = tap($role === 'system_admin' ? User::factory()->create() : User::factory()->forEmployee()->create())->assignRole(array_unique([$role, ...($role === 'system_admin' ? [] : ['employee'])]));
    Sanctum::actingAs($actor);

    $this->patchJson('/api/v1/settings', ['weekend_days' => [6, 5]])
        ->assertOk()
        ->assertJsonPath('data.weekend_days', [5, 6]);

    $entry = AuditLog::query()->where('action', AuditAction::SettingChanged)->sole();
    expect(app(Settings::class)->weekendDays())->toBe([5, 6])
        ->and($entry->new_values)->toBe(['weekend_days' => [5, 6]])
        ->and($entry->actor_user_id)->toBe($actor->id);
})->with(['system_admin', 'hr']);

it('accepts an empty patch without changes', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $this->patchJson('/api/v1/settings', [])->assertOk()->assertJsonPath('data.weekend_days', [5]);

    expect(AuditLog::query()->where('action', AuditAction::SettingChanged)->count())->toBe(0);
});

it('validates the weekend days', function (mixed $days) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $this->patchJson('/api/v1/settings', ['weekend_days' => $days])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('weekend_days');

    expect(app(Settings::class)->weekendDays())->toBe([5]);
})->with([
    'empty' => [[]],
    'not a list' => ['5'],
    'all 7 days (no working day left)' => [[0, 1, 2, 3, 4, 5, 6]],
]);

it('validates each weekend day', function (array $days) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $this->patchJson('/api/v1/settings', ['weekend_days' => $days])->assertUnprocessable();
})->with([
    'out of range' => [[7]],
    'negative' => [[-1]],
    'duplicate' => [[5, 5]],
    'not an integer' => [['friday']],
]);

it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap($role === 'system_admin' ? User::factory()->create() : User::factory()->forEmployee()->create())->assignRole(array_unique([$role, ...($role === 'system_admin' ? [] : ['employee'])])));

    $this->getJson('/api/v1/settings')->assertForbidden();
    $this->patchJson('/api/v1/settings', ['weekend_days' => [5]])->assertForbidden();
})->with(['employee', 'ceo', 'deputy_ceo', 'storekeeper']);

it('requires authentication', function () {
    $this->getJson('/api/v1/settings')->assertUnauthorized();
    $this->patchJson('/api/v1/settings', [])->assertUnauthorized();
});
