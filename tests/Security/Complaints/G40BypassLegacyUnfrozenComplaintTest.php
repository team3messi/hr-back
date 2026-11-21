<?php

declare(strict_types=1);

/*
 * BYPASS PROBE G-07 + G-40 (slave1 re-verify) — CONDITIONAL: only matters if complaints exist from before the
 * 2026_11_21_150000 migration (it adds routing_manager_employee_id with NO backfill). Asserts the SAFE behaviour.
 * Fix: ComplaintVisibilityService::routingManager() trusts the live walk only when the frozen id is NULL
 * (src/Modules/Complaints/Services/ComplaintVisibilityService.php:173), i.e. for every legacy row; and
 * RerouteComplaintsOnManagerChange only handles OPEN complaints and only fires on a manager_employee_id change
 * (InteractionRegistrar.php Department::updated; RerouteComplaintsOnManagerChange.php:39-43).
 *  (1) a legacy CLOSED department complaint: a new manager reads it (the original G-40 "closed ones included");
 *  (2) a legacy OPEN complaint whose routing department has no manager: re-parenting that department under a department
 *      someone else runs (parent_id change, not a manager change → no reroute) makes that person the handler.
 * Legacy is simulated by nulling the column (the frozen trigger allows NOT NULL → NULL).
 * Safe: a backfill (or "null = no department-manager access"), so neither person sees the complaint.
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Organization\Models\Department;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('G-40 bypass: a new manager never reads a legacy (unfrozen) closed complaint of the department', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    // Setup re-aligned to H-30: a legacy (unfrozen) complaint is an HR-channel complaint (the CHECK forbids a
    // department-manager complaint without a frozen manager). The assertion is unchanged.
    DB::table('complaints')->where('id', $c->id)->update(['routing_manager_employee_id' => null, 'channel' => 'hr']);
    // Setup adjusted (owner ruling): H-30 makes the IT manager no longer a handler of a legacy (unfrozen) complaint,
    // so it is closed by an HR-pool member instead. The assertion below is unchanged.
    app(CloseComplaint::class)->handle($c->refresh(), $this->w->admin->fresh(), 'Closed.');

    $newManager = CoreWorld::user($this->w->it);
    $this->w->it->update(['manager_employee_id' => $newManager->employee_id]);

    expect($this->vis->viewerRole($newManager->fresh(), $c->refresh()))->toBe(ViewerRole::None);
});

it('G-40 bypass: re-parenting a manager-less department never hands a legacy complaint to the new ancestor manager', function () {
    $sub = Department::factory()->childOf($this->w->it)->create(['code' => 'SUB']); // no manager: walk → IT manager
    $complainant = CoreWorld::user($sub);
    $c = CoreWorld::file($complainant, [$this->w->opsWorker]);
    expect($c->channel)->toBe(ComplaintChannel::DepartmentManager);
    // Setup re-aligned to H-30: a legacy (unfrozen) complaint is an HR-channel complaint (the CHECK forbids a
    // department-manager complaint without a frozen manager). The assertion is unchanged.
    DB::table('complaints')->where('id', $c->id)->update(['routing_manager_employee_id' => null, 'channel' => 'hr']);

    // Re-aligned to H-30: the legacy complaint is now HR-channel, so an HR member (HRD's $hr) legitimately handles it;
    // the rule under test is about the new ANCESTOR MANAGER, so the department moves under GM (manager without hr).
    $sub->update(['parent_id' => $this->w->gm->id]);

    expect($this->vis->viewerRole($this->w->gmManager->fresh(), $c->refresh()))->toBe(ViewerRole::None);
});
