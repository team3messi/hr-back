<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\PreviewComplaintLevel;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Services\ComplaintSettings;
use Modules\Shared\Services\Settings;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* Security review findings (G-02, G-07 / G-40): the normal-gate side of the fixes. */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('freezes the department manager at filing and moves the complaint to HR when the manager changes', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    expect($c->routing_manager_employee_id)->toBe($this->w->itManager->employee_id);

    $newManager = CoreWorld::user($this->w->it);
    $this->w->it->update(['manager_employee_id' => $newManager->employee_id]);

    $c->refresh();
    expect($c->channel)->toBe(ComplaintChannel::Hr)
        ->and($this->vis->viewerRole($newManager, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->itManager, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::Handler)
        ->and($c->levelChanges()->pluck('reason')->all())->toBe(['filed', 'rerouted'])
        ->and(ComplaintAccessLog::query()->where('complaint_id', $c->id)->where('action', 'rerouted')->whereNull('user_id')->exists())->toBeTrue();
});

it('leaves complaints alone when the manager of an unrelated department changes', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $this->w->ops->update(['manager_employee_id' => $this->w->opsWorker->employee_id]);

    expect($c->refresh()->channel)->toBe(ComplaintChannel::DepartmentManager)
        ->and($this->vis->viewerRole($this->w->itManager, $c))->toBe(ViewerRole::Handler);
});

it('lets only the CEO or the Deputy CEO set the HR director, to an hr holder with an employee record, never themselves', function () {
    foreach ([$this->w->hr, $this->w->sysadmin, $this->w->itManager] as $user) {
        Sanctum::actingAs($user);
        $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $this->w->hr->id])->assertForbidden();
    }

    Sanctum::actingAs($this->w->ceo);
    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $this->w->opsWorker->id])->assertUnprocessable(); // not hr
    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $this->w->ceo->id])->assertUnprocessable();       // itself
    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => $this->w->hr->id])->assertOk();

    Sanctum::actingAs($this->w->deputy);
    $this->patchJson('/api/v1/settings', ['complaints_escalation_user_id' => null])->assertOk();
    expect(app(Settings::class)->get('complaints_escalation_user_id'))->toBeNull();
});

it('never treats a stale director setting as a pool member', function () {
    DB::table('model_has_roles')->where('model_uuid', $this->w->admin->id)
        ->where('role_id', DB::table('roles')->where('name', 'hr')->value('id'))->delete(); // hr removed behind the app's back
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]); // confidential → HR
    expect($this->vis->viewerRole($this->w->admin->fresh(), $c))->toBe(ViewerRole::None)
        ->and(app(ComplaintSettings::class)->director())->toBeNull();
});

it('tells whether a user is a party to any open complaint of an employee (H-01 contract)', function () {
    $vis = $this->vis;
    expect($vis->isPartyToOpenComplaintOf($this->w->ceo, $this->w->employee->employee))->toBeFalse();

    $byName = CoreWorld::file($this->w->employee, [$this->w->deputy]);
    $viaDepartment = CoreWorld::file($this->w->colleague, [$this->w->gm]); // the GM manager runs GM

    $this->w->deputy->update(['is_active' => false]); // active or not
    expect($vis->isPartyToOpenComplaintOf($this->w->deputy->fresh(), $this->w->employee->employee))->toBeTrue()
        ->and($vis->isPartyToOpenComplaintOf($this->w->gmManager, $this->w->colleague->employee))->toBeTrue()
        ->and($vis->isPartyToOpenComplaintOf($this->w->ceo, $this->w->colleague->employee))->toBeFalse() // a GM member, an executive: not a party
        ->and($vis->isPartyToOpenComplaintOf($this->w->gmManager, $this->w->employee->employee))->toBeFalse();

    app(CloseComplaint::class)->handle($viaDepartment, $this->w->hr, 'Done');
    expect($vis->isPartyToOpenComplaintOf($this->w->gmManager, $this->w->colleague->employee))->toBeFalse(); // closed
});

it('records the head at filing for every complaint, and keeps a confidential complaint from that head after a transfer (H-27)', function () {
    $c = CoreWorld::file($this->w->hrStaff, [$this->w->opsWorker], ComplaintLevel::Confidential);
    expect($c->routing_manager_employee_id)->toBe($this->w->hr->employee_id);

    $this->w->hrStaff->employee?->update(['department_id' => $this->w->ops->id]);
    expect($this->vis->viewerRole($this->w->hr->fresh(), $c->refresh()))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->admin, $c))->toBe(ViewerRole::Handler);
});

it('hands a legacy (closed, unfrozen) department complaint to HR, never via the manager walk (G-40 / H-30)', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    // H-30: an OPEN department-manager complaint must keep its frozen manager (database CHECK).
    expect(fn () => DB::transaction(fn () => DB::table('complaints')->where('id', $c->id)->update(['routing_manager_employee_id' => null])))
        ->toThrow(QueryException::class);

    app(CloseComplaint::class)->handle($c, $this->w->itManager, 'Done');
    // Simulate a legacy closed row (closed complaints are frozen by complaints_guard, so bypass it for the setup only).
    DB::statement('ALTER TABLE complaints DISABLE TRIGGER complaints_guard');
    DB::table('complaints')->where('id', $c->id)->update(['routing_manager_employee_id' => null]);
    DB::statement('ALTER TABLE complaints ENABLE TRIGGER complaints_guard');

    $newManager = CoreWorld::user($this->w->it);
    $this->w->it->update(['manager_employee_id' => $newManager->employee_id]);

    expect($this->vis->viewerRole($newManager, $c->refresh()))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->itManager, $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->hr, $c))->toBe(ViewerRole::Handler);
});

it('re-checks each accused separately: one who left keeps their frozen level, the others are re-evaluated (G-09)', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague, $this->w->opsWorker]);
    $this->w->opsWorker->employee?->update(['status' => 'terminated']);
    $this->w->colleague->assignRole('hr');

    expect(app(PreviewComplaintLevel::class)->liveLevel($c->refresh()))
        ->toBe(ComplaintLevel::VeryConfidential);
});
