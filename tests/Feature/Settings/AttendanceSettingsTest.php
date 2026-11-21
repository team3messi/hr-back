<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

function settingsUser(string $role): User
{
    $user = tap($role === 'system_admin' ? User::factory()->create() : User::factory()->forEmployee()->create())->assignRole(array_unique([$role, ...($role === 'system_admin' ? [] : ['employee'])]));
    Sanctum::actingAs($user);

    return $user;
}

it('lets HR (attendance.manage) read every setting', function () {
    settingsUser('hr');

    $this->getJson('/api/v1/settings')->assertOk()
        ->assertJsonPath('data.weekend_days', [5])
        ->assertJsonPath('data.attendance_grace_minutes', 10);
});

it('lets HR and settings managers change the attendance settings (audited)', function (string $role) {
    settingsUser($role);

    $this->patchJson('/api/v1/settings', [
        'attendance_grace_minutes' => 15,
        'attendance_lateness_warning_minutes' => 90,
        'attendance_correction_window_working_days' => 5,
        'attendance_overtime_threshold_minutes' => 30,
    ])->assertOk()
        ->assertJsonPath('data.attendance_grace_minutes', 15)
        ->assertJsonPath('data.attendance_lateness_warning_minutes', 90)
        ->assertJsonPath('data.attendance_correction_window_working_days', 5)
        ->assertJsonPath('data.attendance_overtime_threshold_minutes', 30);

    expect(app(Settings::class)->get('attendance_grace_minutes'))->toBe(15)
        ->and(AuditLog::query()->where('action', AuditAction::SettingChanged)->count())->toBe(4);
})->with(['hr', 'system_admin']);

it('refuses attendance.manage alone the weekend days, alone or mixed with attendance keys (403, nothing changed)', function (array $body) {
    // HR now holds settings.manage (Phase 9); a user with attendance.manage only still may not touch the weekend.
    Sanctum::actingAs(tap(User::factory()->create())->givePermissionTo('attendance.manage'));

    $this->patchJson('/api/v1/settings', $body)->assertForbidden();

    expect(app(Settings::class)->weekendDays())->toBe([5])
        ->and(app(Settings::class)->get('attendance_grace_minutes'))->toBe(10);
})->with([
    'weekend only' => [['weekend_days' => [5, 6]]],
    'mixed' => [['weekend_days' => [5, 6], 'attendance_grace_minutes' => 20]],
]);

it('refuses users with neither permission, before validating', function (string $role) {
    settingsUser($role);

    $this->getJson('/api/v1/settings')->assertForbidden();
    $this->patchJson('/api/v1/settings', ['attendance_grace_minutes' => 999])->assertForbidden();
})->with(['employee', 'ceo', 'storekeeper']);

it('validates the attendance settings', function (string $key, mixed $value) {
    settingsUser('hr');

    $this->patchJson('/api/v1/settings', [$key => $value])->assertUnprocessable()->assertJsonValidationErrors($key);
})->with([
    ['attendance_grace_minutes', -1],
    ['attendance_grace_minutes', 61],
    ['attendance_grace_minutes', 'ten'],
    ['attendance_lateness_warning_minutes', 0],
    ['attendance_lateness_warning_minutes', 1441],
    ['attendance_correction_window_working_days', 0],
    ['attendance_correction_window_working_days', 31],
    ['attendance_correction_window_working_days', 2.5],
    ['attendance_overtime_threshold_minutes', -1],
    ['attendance_overtime_threshold_minutes', 241],
]);

it('accepts the boundaries', function (string $key, int $value) {
    settingsUser('hr');

    $this->patchJson('/api/v1/settings', [$key => $value])->assertOk()->assertJsonPath("data.{$key}", $value);
})->with([
    ['attendance_grace_minutes', 0], ['attendance_grace_minutes', 60],
    ['attendance_lateness_warning_minutes', 1], ['attendance_lateness_warning_minutes', 1440],
    ['attendance_correction_window_working_days', 1], ['attendance_correction_window_working_days', 30],
    ['attendance_overtime_threshold_minutes', 0], ['attendance_overtime_threshold_minutes', 240],
]);
