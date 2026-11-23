<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Low item). Target area: tests/Security/Complaints/. G-38.
 * Finding (docs/security/audit-2026-11.md §3): accusing a parent department that contains HR, when the parent itself is not flagged
 * `is_admin_hr`, does not force very_confidential. Still open: LevelResolver::forDepartment only checks whether the
 * accused department is IN the flagged subtree (isAdminHrDepartment), never whether its subtree CONTAINS a flagged one.
 * Scenario: an "Administration" department (no manager) is the parent of HRD (is_admin_hr). An OPS worker accuses
 * Administration: the complaint is accused against every HR member, yet it stays "normal".
 * SAFE behaviour: a department whose subtree contains an Admin/HR department forces very_confidential (reason
 * administration_hr_department), exactly like accusing HRD itself. Guard: an unrelated department stays normal.
 * Owner decision (2026-11-22): the ROOT department is exempt: a complaint against the whole company stays normal and
 * waits in HR (guard below). Owner refinement (2026-11-22, later): ONLY when there is exactly ONE top-level department
 * (it really is the whole company); with several roots, a root containing HR is treated like any department containing
 * HR (very confidential). The world below therefore hangs every other root under CO.
 * Fails today: forced level is Normal.
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Services\LevelResolver;
use Modules\Organization\Models\Department;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    // Owner decision (2026-11-22): the ROOT department (the whole company) is exempt from G-38, so ADM is NOT a root here.
    $this->company = Department::factory()->create(['code' => 'CO']);
    $this->administration = Department::factory()->childOf($this->company)->create(['code' => 'ADM']);
    $this->w->hrd->update(['parent_id' => $this->administration->id]);
    // Exactly one root (CO): every other top-level department of the world goes under it.
    Department::query()->whereNull('parent_id')->whereKeyNot($this->company->id)->update(['parent_id' => $this->company->id]);
});

function g38Level($test, Department $accused): ComplaintLevel
{
    return app(LevelResolver::class)->forParty(CoreWorld::employeeOf($test->w->opsWorker), ComplaintPartyType::Department, $accused->refresh())['level'];
}

it('G-38: accusing the parent department of Administration & HR forces very confidential', function () {
    expect(g38Level($this, $this->administration))->toBe(ComplaintLevel::VeryConfidential);
});

it('G-38 guard: accusing the HR department itself forces very confidential, an unrelated one stays normal', function () {
    expect(g38Level($this, $this->w->hrd))->toBe(ComplaintLevel::VeryConfidential)
        ->and(g38Level($this, Department::factory()->childOf($this->company)->create()))->toBe(ComplaintLevel::Normal);
});

it('G-38 guard (owner): with ONE root, accusing it (the whole company) is not forced very confidential, although its subtree holds HR', function () {
    // The complainant works inside the company, so the normal "complainant's own department" rule (confidential) may
    // apply; only the G-38 HR escalation must not.
    $r = app(LevelResolver::class)->forParty(CoreWorld::employeeOf($this->w->opsWorker), ComplaintPartyType::Department, $this->company->refresh());
    expect($r['level'])->not->toBe(ComplaintLevel::VeryConfidential)
        ->and($r['reason'])->not->toBe(ForcedLevelReason::AdministrationHrDepartment);
});

it('G-38 (owner): with SEVERAL top-level departments, the root that contains HR forces very confidential', function () {
    Department::factory()->create(['code' => 'ROOT2']); // a second root: CO is no longer the whole company
    expect(Department::query()->whereNull('parent_id')->count())->toBe(2)
        ->and(g38Level($this, $this->company))->toBe(ComplaintLevel::VeryConfidential);
});

it('G-38 guard (owner): with several roots, a root that does not contain HR stays normal', function () {
    $other = Department::factory()->create(['code' => 'ROOT2']);
    expect(g38Level($this, $other))->toBe(ComplaintLevel::Normal);
});
