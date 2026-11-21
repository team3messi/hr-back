<?php

declare(strict_types=1);

/*
 * BYPASS PROBE P-B01 / H-18 (slave1 re-verify) — LOW / owner-intent check. Asserts the SAFE behaviour.
 * Fix: hrPoolFor() drops HR members who are CURRENTLY a manager of the complainant from a confidential complaint
 * (src/Modules/Complaints/Services/ComplaintVisibilityService.php:389-392, live isManagerOf()).
 * Scenario: hrStaff (HRD, head = $hr holding hr) files a confidential complaint (to keep it from $hr), then is transferred
 * to OPS. $hr is no longer "the complainant's head" and now reads the complaint the complainant chose to hide from them.
 * Safe (if the owner intends "the head at filing"): $hr stays excluded (freeze the head chain at filing, like G-40).
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('P-B01 bypass: the former head (with hr) does not gain a confidential complaint when the complainant is transferred', function () {
    $c = CoreWorld::file($this->w->hrStaff, [$this->w->opsWorker], ComplaintLevel::Confidential);
    expect($this->vis->viewerRole($this->w->hr->fresh(), $c))->toBe(ViewerRole::None); // precondition (fixed P-B01)

    $this->w->hrStaff->employee?->update(['department_id' => $this->w->ops->id]);

    expect($this->vis->viewerRole($this->w->hr->fresh(), $c->refresh()))->toBe(ViewerRole::None);
});
