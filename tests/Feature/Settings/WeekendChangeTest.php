<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;

// Owner decision 2026-11-19: a weekday cannot become a weekend day while an active schedule's current or
// future hours version still has hours on it. Carbon weekdays: 5 = Friday (default weekend), 6 = Saturday.

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-19 10:00:00');
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('administration'));
});

it('refuses a new weekend day that an active schedule still uses, listing the schedules', function () {
    $morning = WorkSchedule::factory()->withHours()->create(['name_ar' => 'صباحي', 'name_en' => 'Morning']);
    $night = WorkSchedule::factory()->withHours('22:00', '06:00', [6], crossesMidnight: true)->create(['name_ar' => 'ليلي', 'name_en' => 'Night']);
    WorkSchedule::factory()->withHours(weekdays: [0, 1])->create(); // no Saturday hours

    $response = $this->patchJson('/api/v1/settings', ['weekend_days' => [5, 6]], ['Accept-Language' => 'en'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('weekend_days');

    expect($response->json('errors.weekend_days'))->toBe([
        'These active schedules have working hours on a new weekend day. Change their hours first:',
        "Morning ({$morning->id})", // ordered by Arabic name: صباحي before ليلي
        "Night ({$night->id})",
    ])
        ->and(app(Settings::class)->weekendDays())->toBe([5])
        ->and(AuditLog::query()->where('action', AuditAction::SettingChanged)->exists())->toBeFalse();
});

it('returns the error in Arabic', function () {
    $schedule = WorkSchedule::factory()->withHours()->create(['name_ar' => 'صباحي']);

    expect($this->patchJson('/api/v1/settings', ['weekend_days' => [5, 6]], ['Accept-Language' => 'ar'])->json('errors.weekend_days'))->toBe([
        'هذه الدوامات الفعّالة تحتوي على ساعات عمل في يوم عطلة أسبوعية جديد. عدّل أوقاتها أولاً:',
        "صباحي ({$schedule->id})",
    ]);
});

it('refuses when only a future version has hours on the new weekend day', function () {
    WorkSchedule::factory()
        ->withHours(weekdays: [0, 1], effectiveFrom: '2026-01-01')
        ->withHours(weekdays: [6, 0], effectiveFrom: '2026-12-01')
        ->create();

    $this->patchJson('/api/v1/settings', ['weekend_days' => [5, 6]])->assertUnprocessable()->assertJsonValidationErrors('weekend_days');
});

it('ignores past versions, inactive schedules and schedules without hours on the new day', function () {
    WorkSchedule::factory()
        ->withHours(weekdays: [6, 0], effectiveFrom: '2026-01-01')   // past version with Saturday
        ->withHours(weekdays: [0, 1], effectiveFrom: '2026-11-01')   // current version without it
        ->create();
    WorkSchedule::factory()->withHours()->create(['is_active' => false]);
    WorkSchedule::factory()->withHours(weekdays: [0, 1, 2])->create();

    $this->patchJson('/api/v1/settings', ['weekend_days' => [5, 6]])->assertOk()->assertJsonPath('data.weekend_days', [5, 6]);
});

it('only checks the newly added days: removing or keeping weekend days is always allowed', function () {
    app(Settings::class)->set('weekend_days', [5, 6]);
    WorkSchedule::factory()->withHours(weekdays: [0, 1, 2, 3, 4])->create();

    $this->patchJson('/api/v1/settings', ['weekend_days' => [5]])->assertOk()->assertJsonPath('data.weekend_days', [5]);
    $this->patchJson('/api/v1/settings', ['weekend_days' => [5]])->assertOk();
});

it('checks a version that starts today as the current one', function () {
    WorkSchedule::factory()
        ->withHours(weekdays: [0, 1], effectiveFrom: '2026-01-01')
        ->withHours(weekdays: [6], effectiveFrom: '2026-11-19')
        ->create();

    $this->patchJson('/api/v1/settings', ['weekend_days' => [5, 6]])->assertUnprocessable()->assertJsonValidationErrors('weekend_days');
});
