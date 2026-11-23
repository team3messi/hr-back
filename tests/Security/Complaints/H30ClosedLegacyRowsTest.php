<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (re-verification of the decided H-30 CHECK). The CHECK was implemented as
 * (channel <> 'department_manager' OR routing_manager_employee_id IS NOT NULL OR status = 'closed'): CLOSED legacy rows
 * keep channel department_manager with no frozen manager. For such a row the routing manager falls back to the LIVE walk
 * (G-40), so a manager appointed AFTER the complaint (and after its closing) reads it.
 * Scenario: a closed legacy complaint of IT (department_manager, routing manager NULL); HR appoints a new IT manager;
 * the new manager GETs the complaint. Safe (H-30: "legacy complaints are treated as HR channel"; G-40: a new manager
 * never reads a complaint routed before the appointment): ViewerRole::None / 404 for the new manager.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

it('H-30 / G-40: a closed legacy department-manager complaint is never handed to a manager appointed later', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();

    $c = Complaint::factory()->create([
        'complainant_employee_id' => $w->employee->employee_id,
        'submitted_by_user_id' => $w->employee->id,
        'routing_department_id' => $w->it->id,
        'channel' => ComplaintChannel::DepartmentManager,
        'routing_manager_employee_id' => null, // legacy row (filed before the frozen-manager column)
        'status' => ComplaintStatus::Closed,
        'closed_at' => now()->subDays(30),
    ]);

    $newManager = CoreWorld::user($w->it);
    $w->it->update(['manager_employee_id' => $newManager->employee_id]);

    expect(app(ComplaintVisibility::class)->viewerRole($newManager->fresh(), $c->refresh()))->toBe(ViewerRole::None);
    Sanctum::actingAs($newManager->fresh());
    $this->getJson("/api/v1/complaints/{$c->id}")->assertNotFound();
});
