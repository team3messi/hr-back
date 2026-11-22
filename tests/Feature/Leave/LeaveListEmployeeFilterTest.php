<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Organization\Models\Department;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
    $this->colleague = lvEmployee(['department_id' => $this->team['department']->id]);
    $this->stranger = lvTeam(); // another department, outside the head's scope
    $annual = lvType('annual');
    $this->mine = lvRequest($this->team['employee'], $annual, ['2026-11-10']);
    $this->theirs = lvRequest($this->colleague, $annual, ['2026-11-11']);
    $this->foreign = lvRequest($this->stranger['employee'], $annual, ['2026-11-12']);
});

it('narrows a department head\'s leave list to one employee of their subtree', function () {
    Sanctum::actingAs($this->team['managerUser']);

    $ids = collect($this->getJson("/api/v1/leave-requests?employee_id={$this->team['employee']->id}")->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toBe([$this->mine->id]);
});

it('narrows the list for an employee of a child department too', function () {
    $child = Department::factory()->create(['parent_id' => $this->team['department']->id]);
    $deep = lvEmployee(['department_id' => $child->id]);
    $leave = lvRequest($deep, lvType('annual'), ['2026-11-13']);
    Sanctum::actingAs($this->team['managerUser']);

    expect(collect($this->getJson("/api/v1/leave-requests?employee_id={$deep->id}")->assertOk()->json('data'))->pluck('id')->all())->toBe([$leave->id]);
});

it('answers an empty list (not 403, never extra rows) for an employee outside the head\'s scope', function (bool $upper) {
    Sanctum::actingAs($this->team['managerUser']);
    $id = $upper ? strtoupper($this->stranger['employee']->id) : $this->stranger['employee']->id;

    $r = $this->getJson("/api/v1/leave-requests?employee_id={$id}")->assertOk();

    expect($r->json('data'))->toBe([])->and($r->json('meta.total'))->toBe(0);
})->with(['canonical id' => [false], 'upper-case id' => [true]]);

it('applies the filter for HR (sees all) as well', function () {
    Sanctum::actingAs($this->team['hr']);

    expect(collect($this->getJson("/api/v1/leave-requests?employee_id={$this->stranger['employee']->id}")->assertOk()->json('data'))->pluck('id')->all())->toBe([$this->foreign->id]);
});
