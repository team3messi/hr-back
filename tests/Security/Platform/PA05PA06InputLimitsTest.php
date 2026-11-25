<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Low items). Target: tests/Security/Platform/.
 * P-A05: id arrays have no size cap (privileged DoS: each element runs its own `exists` query and `distinct` is
 * quadratic). Still open: e.g. Calendar/Http/Requests/SaveOverrideRequest.php `employee_ids` / `department_ids`
 * => ['sometimes', 'array'] and Circulars/Http/Requests/PublishCircularRequest.php `department_ids` (min:1, no max).
 * P-A06: a malformed request-history `cursor` → 500. Still open: Requests/Http/Requests/RequestHistoryRequest.php
 * validates `cursor` as a plain string; a well-formed (base64 JSON) cursor with non-date / non-uuid values reaches
 * PostgreSQL in ListEmployeeRequestHistory::cursorPaginate → invalid input syntax → 500.
 * SAFE BEHAVIOUR (docs/security/audit-2026-11.md §6.1): "`max:` on arrays; a bad cursor → 422".
 * Contract note: the cap is at most 1000 elements (the test sends 1001); the size error is reported on the array key
 * itself (errors.employee_ids / errors.department_ids), not only per element.
 * Tagged tests FAIL today: P-A05 → only per-element `exists` errors (no error on the array key); P-A06 → 500.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-19 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
});

/** @return list<string> */
function pa05Ids(int $count): array
{
    return array_map(fn (): string => (string) Str::uuid(), range(1, $count));
}

it('P-A05: a schedule override with 1001 employee ids is refused on the array size', function () {
    actingAsUser(userWithRoleList(Role::Hr));
    $schedule = WorkSchedule::factory()->withHours('12:00', '13:00')->create();

    $r = $this->postJson('/api/v1/schedule-overrides', [
        'work_schedule_id' => $schedule->id, 'name_ar' => 'دوام', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-02',
        'applies_to_everyone' => false, 'employee_ids' => pa05Ids(1001),
    ]);

    expect($r->status())->toBe(422)
        ->and(array_keys($r->json('errors') ?? []))->toContain('employee_ids');
});

it('P-A05: a circular to 1001 departments is refused on the array size', function () {
    actingAsUser(userWithRoleList(Role::Hr));

    $r = $this->postJson('/api/v1/circulars', [
        'scope' => 'departments', 'department_ids' => pa05Ids(1001), 'title' => 'Notice', 'body' => 'Body',
    ]);

    expect($r->status())->toBe(422)
        ->and(array_keys($r->json('errors') ?? []))->toContain('department_ids');
});

it('P-A06: a malformed request-history cursor is a 422, not a 500', function () {
    $user = actingAsUser(userWithRoleList());
    $cursor = rtrim(strtr(base64_encode((string) json_encode(['submitted_at' => 'not-a-date', 'id' => 'not-a-uuid', '_pointsToNextItems' => true])), '+/', '-_'), '=');

    $status = $this->getJson("/api/v1/employees/{$user->employee_id}/request-history?cursor={$cursor}")->status();

    expect($status)->toBe(422, "P-A06: a malformed cursor answered {$status}");
});

it('P-A06 guard: the request history without a cursor still answers 200', function () {
    $user = actingAsUser(userWithRoleList());

    $this->getJson("/api/v1/employees/{$user->employee_id}/request-history")->assertOk();
});
