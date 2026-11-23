<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC , owner decisions H-25, H-27, H-30 (§6.3, DECIDED). Written from docs/security/audit-2026-11.md only.
 * H-26 and H-28 already have specs: Organization/G07BypassMoveEmployeeUnderSelfTest.php, Leave/H21BypassPastHolidayRefundTest.php;
 * H-27 (head at filing) is Complaints/PB01BypassComplainantTransferredTest.php.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

/*
 * H-25 (owner): "CEO delegates stay excluded from complaints against the Deputy even after the Deputy's role is REMOVED
 * (the complaint is against that person)." Scenario: a complaint against the Deputy (forced very confidential → CEO);
 * the seat is moved on the server (identity:revoke-role); the former Deputy is now an ordinary employee, so the
 * "executive is a party" check no longer sees them and the CEO's delegate becomes a handler.
 * Safe: the delegate stays ViewerRole::None and gets 404.
 */
it('H-25: a CEO delegate never sees a complaint against a former Deputy CEO whose role was removed', function () {
    $delegate = CoreWorld::user($this->w->gm);
    $c = CoreWorld::file($this->w->employee, [$this->w->deputy]);
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));
    $this->artisan('identity:revoke-role', ['email' => $this->w->deputy->email, 'role' => 'deputy_ceo'])->assertSuccessful();

    expect($this->vis->viewerRole($delegate->fresh(), $c->refresh()))->toBe(ViewerRole::None);
    Sanctum::actingAs($delegate->fresh());
    $this->getJson("/api/v1/complaints/{$c->id}")->assertNotFound();
});

/*
 * H-27 (owner): "for a confidential complaint, BOTH the head at filing and the current head after a transfer are
 * excluded." The head-at-filing half is PB01BypassComplainantTransferredTest. This guard covers the current head:
 * after the complainant moves to IT, IT's manager (who also holds hr) must not handle the confidential complaint.
 */
it('H-27 guard: the complainant\'s current head (holding hr) is excluded from a confidential complaint after a transfer', function () {
    $this->w->itManager->assignRole('hr');
    $c = CoreWorld::file($this->w->hrStaff, [$this->w->opsWorker], ComplaintLevel::Confidential);
    $this->w->hrStaff->employee?->update(['department_id' => $this->w->it->id]);

    expect($this->vis->viewerRole($this->w->itManager->fresh(), $c->refresh()))->toBe(ViewerRole::None);
});

/*
 * H-30 (owner: no backfill, legacy complaints are treated as HR channel) + database rule (the project's interpretation of the
 * owner's "NOT NULL from now on", which the owner may override): CHECK (channel <> 'department_manager' OR
 * routing_manager_employee_id IS NOT NULL). A literal NOT NULL is impossible: complaints filed straight to HR, the CEO or
 * the Deputy have no department manager.
 */
it('H-30: the database refuses a department-manager-channel complaint without a frozen routing manager', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    expect($c->channel)->toBe(ComplaintChannel::DepartmentManager);

    $constraint = collect(DB::select("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid = 'complaints'::regclass AND contype = 'c'"))
        ->first(fn ($row): bool => str_contains($row->def, 'department_manager') && str_contains($row->def, 'routing_manager_employee_id'));
    expect($constraint)->not->toBeNull('H-30: no CHECK ties the department_manager channel to routing_manager_employee_id');

    expect(fn () => Complaint::factory()->create(['channel' => ComplaintChannel::DepartmentManager, 'routing_manager_employee_id' => null]))
        ->toThrow(QueryException::class);
});

it('H-30: no department-manager-channel complaint without a frozen manager remains (legacy rows are HR channel)', function () {
    CoreWorld::file($this->w->employee, [$this->w->colleague]);

    expect(DB::table('complaints')->where('channel', 'department_manager')->whereNull('routing_manager_employee_id')->count())->toBe(0);
});
