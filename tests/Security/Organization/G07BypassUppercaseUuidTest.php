<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-07 / H-03). Target area: tests/Security/Organization/.
 * Fix reviewed: DepartmentRules::assertNotSelfAppointed (DepartmentRules.php:74) compares
 * `$actor->employee_id === $managerEmployeeId` and assertNoSelfReach (:93) uses in_array(..., true) on the RAW request
 * string. The 'uuid' rule and Rule::exists accept an UPPER-CASE uuid (Str::isUuid is case-insensitive; Postgres uuid
 * columns compare case-insensitively) and the uuid column stores it lower-case. So
 * PATCH /departments/{d} {manager_employee_id: STRTOUPPER(own employee id)} (and POST /departments, and a parent move
 * with an upper-case parent_id) skips the self check and makes the caller manager.
 * Safe: 403 (or 422) and nothing changes.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
    $this->hrEmployeeId = (string) $this->team['hr']->employee_id;
    expect($this->hrEmployeeId)->not->toBe('');
});

it('G-07 bypass: an upper-case own employee id never makes HR a department manager (update)', function () {
    Sanctum::actingAs($this->team['hr']);
    $dept = $this->team['department'];

    $status = $this->patchJson("/api/v1/departments/{$dept->id}", ['manager_employee_id' => strtoupper($this->hrEmployeeId)])->status();

    expect($status)->toBeIn([403, 422])
        ->and($dept->fresh()->manager_employee_id)->not->toBe($this->hrEmployeeId);
});

it('G-07 bypass: an upper-case own employee id never makes HR a department manager (create)', function () {
    Sanctum::actingAs($this->team['hr']);

    $status = $this->postJson('/api/v1/departments', [
        'code' => 'BYP7', 'name_ar' => 'قسم', 'name_en' => 'Dept', 'parent_id' => $this->team['department']->id, 'manager_employee_id' => strtoupper($this->hrEmployeeId),
    ])->status();

    expect($status)->toBeIn([403, 422])
        ->and(Department::query()->where('manager_employee_id', $this->hrEmployeeId)->exists())->toBeFalse();
});

it('G-07 bypass: an upper-case parent id never moves a department under one HR heads', function () {
    $own = Department::factory()->create();
    makeDepartmentManager($this->team['hr']->employee()->firstOrFail(), $own); // appointed earlier by someone else
    $dept = $this->team['department'];
    $originalParent = $dept->parent_id;
    Sanctum::actingAs($this->team['hr']);

    $status = $this->patchJson("/api/v1/departments/{$dept->id}", ['parent_id' => strtoupper($own->id)])->status();

    expect($status)->toBeIn([403, 422])
        ->and($dept->fresh()->parent_id)->toBe($originalParent);
});
