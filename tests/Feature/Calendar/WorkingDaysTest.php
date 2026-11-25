<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\Holiday;
use Modules\Identity\Enums\Role;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('returns every date with its weekend, holiday and working-day status', function () {
    Holiday::factory()->create(['name_ar' => 'عطلة رسمية', 'name_en' => 'Official holiday', 'starts_on' => '2026-11-17', 'ends_on' => '2026-11-17']);
    actingAsUser(userWithRoleList());

    $response = $this->getJson('/api/v1/calendar/working-days?from=2026-11-15&to=2026-11-21', ['Accept-Language' => 'en'])
        ->assertOk()
        ->assertJsonCount(7, 'data');

    expect($response->json('data.0'))->toBe([
        'date' => '2026-11-15', 'weekday' => 0, 'is_weekend' => false, 'is_holiday' => false,
        'holiday_name' => null, 'holidays' => [], 'is_working_day' => true,
    ])
        ->and($response->json('data.2.is_holiday'))->toBeTrue()
        ->and($response->json('data.2.holiday_name'))->toBe('Official holiday')
        ->and($response->json('data.2.is_working_day'))->toBeFalse()
        ->and($response->json('data.5.date'))->toBe('2026-11-20')
        ->and($response->json('data.5.is_weekend'))->toBeTrue()
        ->and($response->json('data.5.is_working_day'))->toBeFalse();
});

it('lists every holiday covering a date and shows yearly holidays in later years', function () {
    Holiday::factory()->create(['name_ar' => 'أ', 'starts_on' => '2025-11-16', 'ends_on' => '2025-11-16', 'repeats_yearly' => true]);
    Holiday::factory()->create(['name_ar' => 'ب', 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-18']);
    actingAsUser(userWithRoleList());

    $this->getJson('/api/v1/calendar/working-days?from=2026-11-16&to=2026-11-16', ['Accept-Language' => 'ar'])
        ->assertJsonPath('data.0.holiday_name', 'أ')
        ->assertJsonCount(2, 'data.0.holidays');
});

it('follows the weekend setting', function () {
    app(Settings::class)->set('weekend_days', [5, 6]);
    actingAsUser(userWithRoleList());

    $this->getJson('/api/v1/calendar/working-days?from=2026-11-21&to=2026-11-21')->assertJsonPath('data.0.is_weekend', true);
});

it('accepts a 366-day range and rejects a longer one', function () {
    actingAsUser(userWithRoleList());

    $this->getJson('/api/v1/calendar/working-days?from=2028-01-01&to=2028-12-31')->assertOk()->assertJsonCount(366, 'data');
    $this->getJson('/api/v1/calendar/working-days?from=2027-01-01&to=2028-01-02')->assertUnprocessable()->assertJsonValidationErrors('to');
});

it('validates the parameters', function (string $query, array $errors) {
    actingAsUser(userWithRoleList());

    $this->getJson('/api/v1/calendar/working-days'.$query)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'missing' => ['', ['from', 'to']],
    'bad format' => ['?from=15-11-2026&to=2026-11-21', ['from']],
    'to before from' => ['?from=2026-11-21&to=2026-11-15', ['to']],
]);

it('is available to every logged-in role', function (Role $role) {
    actingAsUser(userWithRoleList($role));

    $this->getJson('/api/v1/calendar/working-days?from=2026-11-15&to=2026-11-21')->assertOk();
})->with([...plainRoles(), 'hr' => [Role::Hr]]);

it('requires authentication', function () {
    $this->getJson('/api/v1/calendar/working-days?from=2026-11-15&to=2026-11-21')->assertUnauthorized();
});
