<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Low item). Target area: tests/Security/Complaints/. P-B02.
 * Finding (docs/security/audit-2026-11.md §6.1): a handler sees `related_complaint_id`, even when it points to a hidden very
 * confidential complaint. Still open: ComplaintResource::toArray returns $complaint->related_complaint_id to every
 * complainant/handler view with no visibility check.
 * Scenario: an employee files a very confidential complaint against HR (not visible to their IT manager), then a normal
 * complaint against a colleague that refers to it. The IT manager handles the second one and learns the id (and so the
 * existence) of the hidden complaint.
 * SAFE behaviour (audit text): `related_complaint_id` is null unless the viewer can see the related complaint.
 * Guard: the complainant (who sees both) still gets the id.
 * Fails today: the IT manager's response carries the hidden complaint's id.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ViewerRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $vis = app(ComplaintVisibility::class);

    $this->hidden = CoreWorld::file($this->w->employee, [$this->w->hr]);
    $this->linked = app(FileComplaint::class)->handle(
        $this->w->employee,
        ComplaintLevel::Normal,
        [['type' => ComplaintPartyType::Employee, 'id' => CoreWorld::employeeOf($this->w->colleague)->id]],
        'Follow-up',
        'Refers to my earlier complaint',
        $this->hidden->id,
    )->refresh();

    expect($vis->viewerRole($this->w->itManager, $this->hidden->refresh()))->toBe(ViewerRole::None)
        ->and($vis->viewerRole($this->w->itManager, $this->linked))->toBe(ViewerRole::Handler);
});

it('P-B02: a handler does not learn the id of a related complaint they cannot see', function () {
    Sanctum::actingAs($this->w->itManager);

    expect($this->getJson("/api/v1/complaints/{$this->linked->id}")->assertOk()->json('data.related_complaint_id'))->toBeNull();
});

it('P-B02 guard: the complainant still sees the id of their own related complaint', function () {
    Sanctum::actingAs($this->w->employee);

    expect($this->getJson("/api/v1/complaints/{$this->linked->id}")->assertOk()->json('data.related_complaint_id'))->toBe($this->hidden->id);
});
