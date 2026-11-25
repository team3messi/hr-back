<?php

declare(strict_types=1);

/*
 * E2E sweep (2026-11-24): a JSON number too large for an int (e.g. 99999999999999999999) arrives as a PHP float; Laravel's
 * date comparison rules (before / after / *_or_equal, against `today` or another field) hand it to Carbon, which threw a
 * TypeError (trim() on a float) → 500. Such a value is simply not a date: 422 like any other wrong type.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/../Employees/Support/helpers.php';

it('treats a float as an invalid date in date comparison rules instead of crashing', function (array $data, array $rules) {
    $validator = Validator::make($data, $rules);

    expect($validator->fails())->toBeTrue();
})->with([
    'compared field is a float' => [['from' => 1.0E+20, 'to' => '2026-11-05'], ['from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d', 'after_or_equal:from']]],
    'value is a float' => [['from' => '2026-11-01', 'to' => 1.0E+20], ['from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d', 'after_or_equal:from']]],
    'before today, no format' => [['d' => 1.0E+20], ['d' => ['before:today']]],
    'before today, with format' => [['d' => 1.0E+20], ['d' => ['date_format:Y-m-d', 'before:today']]],
    'after another field, no format' => [['a' => '2026-11-01', 'b' => 1.5], ['b' => ['after:a']]],
]);

it('keeps valid date comparisons working', function () {
    expect(Validator::make(['from' => '2026-11-01', 'to' => '2026-11-05'], ['to' => ['date_format:Y-m-d', 'after_or_equal:from']])->passes())->toBeTrue()
        ->and(Validator::make(['from' => '2026-11-06', 'to' => '2026-11-05'], ['to' => ['date_format:Y-m-d', 'after_or_equal:from']])->fails())->toBeTrue()
        ->and(Validator::make(['d' => '2000-01-01'], ['d' => ['before:today']])->passes())->toBeTrue();
});

it('answers 422 (not 500) when a batch release gets a huge number as a date', function (string $field) {
    $this->seed(RolesAndPermissionsSeeder::class);
    $device = AttendanceDevice::factory()->create();
    Sanctum::actingAs(userWithRoles([Role::Hr]));

    $body = ['device_id' => $device->id, 'reason' => 'outage', 'from' => '2026-11-01', 'to' => '2026-11-05'];
    $raw = str_replace('"'.$body[$field].'"', '99999999999999999999', (string) json_encode($body));

    $this->call('POST', '/api/v1/attendance/quarantined-punches/release-batch', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $raw)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with(['from', 'to']);
