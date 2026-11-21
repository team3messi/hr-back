<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (round-3 re-verification of H-25 and H-29). Each asserts the SAFE behaviour.
 *  H-25 (b): the complaint accuses a DEPARTMENT the Deputy manages (the Deputy is a party as its manager, V23); the seat
 *            is then removed on the server. Safe: CEO delegates still never see it.
 *  H-29 (b): HR requests a reset for an ORDINARY account without an email (pending approval); before the approval the
 *            CEO grants that account hr. Safe: the pending request can no longer be approved (the account is now
 *            sensitive: H-29 forbids the approval path), no readable password reaches the approver.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('H-25 bypass (b): a CEO delegate never sees a complaint against a department run by a former Deputy', function () {
    $this->w->ops->update(['manager_employee_id' => $this->w->deputy->employee_id]);
    $delegate = CoreWorld::user($this->w->gm);
    $c = CoreWorld::file($this->w->employee, [$this->w->ops]);
    app(CreateComplaintDelegation::class)->handle($this->w->ceo, ComplaintChannel::Ceo, $delegate, now(), now()->addDays(5));
    $this->artisan('identity:revoke-role', ['email' => $this->w->deputy->email, 'role' => 'deputy_ceo'])->assertSuccessful();

    expect(app(ComplaintVisibility::class)->viewerRole($delegate->fresh(), $c->refresh()))->toBe(ViewerRole::None);
});

it('H-29 bypass (b): a pending no-email reset cannot be approved once the account became sensitive', function () {
    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null]);
    $target = tap(User::factory()->forEmployee($employee)->create())->assignRole('employee')->refresh();
    $target->forceFill(['last_login_at' => now()->subDay()])->save();

    Sanctum::actingAs($this->w->hr);
    $id = $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertStatus(202)->json('data.id');

    $this->artisan('identity:grant-role', ['email' => $employee->employee_number, 'role' => 'hr']);
    if (! $target->fresh()->hasRole('hr')) { // the command keys on email; grant through the API instead
        Sanctum::actingAs($this->w->ceo);
        $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']]);
    }
    expect($target->fresh()->hasRole('hr'))->toBeTrue('setup: the account did not become sensitive');

    Sanctum::actingAs($this->w->deputy);
    $r = $this->postJson("/api/v1/password-reset-requests/{$id}/approve");
    expect($r->status())->toBeIn([403, 404, 409, 422])
        ->and($r->json('data.temporary_password'))->toBeNull();
});
