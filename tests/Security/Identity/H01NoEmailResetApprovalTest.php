<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: H-01 addition (owner): accounts WITHOUT an email are reset through an approval:
 * HR submits (POST /users/{id}/temporary-password → 202, a pending password_reset_requests row), the CEO or the Deputy
 * CEO approves (POST /password-reset-requests/{id}/approve → 200), and the one-time password is shown ONCE to the
 * APPROVER. The owner notes the G-03 hole moves to the approver, hence:
 * (1) an approver who is a PARTY (accused, incl. as manager of an accused department) to ANY open complaint of that
 * employee cannot approve (403); the other seat holder, if not a party, may;
 * (2) at the first login after such a reset the user sees a security notice: who requested, who approved, and the
 * recent login history;
 * (3) every new account requires an email (422 without), so the no-email path stays rare.
 *
 * CONTRACT fixed here :
 * POST /api/v1/users/{id}/temporary-password (no-email account) → 202 {data: {id, status: "pending"}}, no password.
 * POST /api/v1/password-reset-requests/{id}/approve → 200 {data: {temporary_password: "<one-time>"}} | 403.
 * GET /api/v1/auth/me (and the login response, same shape) → data.security_notice = {
 * reset_requested_by: {id, name}, reset_approved_by: {id, name}, reset_at: ISO-8601,
 * recent_logins: [{at: ISO-8601, ip_address: string|null}, …] // newest first, last 10 }
 * present until the user changes the password (null otherwise).
 * All tagged tests FAIL on d2b4500 (the endpoints do not exist yet); the untagged guard passes.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Complaints/LegacyCeoComplaintSupport.php'; // V30 (4): complaints against the CEO filed before V30

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();

    // A complainant WITHOUT an email (logs in by employee number, password "password1" from the factory).
    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null, 'employee_number' => 'NOMAIL-1']);
    $this->victim = tap(User::factory()->forEmployee($employee)->create())->assignRole('employee')->refresh();
    expect($this->victim->email)->toBeNull();
});

/** HR asks for the reset; returns the pending request id (the response must not carry a password). */
function h01Request($test, User $hr, User $target): ?string
{
    Sanctum::actingAs($hr);
    $r = $test->postJson("/api/v1/users/{$target->id}/temporary-password");
    expect($r->status())->toBe(202, 'H-01: a no-email reset must become a pending approval request (202), got '.$r->status());
    expect($r->json('data.temporary_password'))->toBeNull('H-01: HR received the password');

    return $r->json('data.id');
}

it('H-01 (1): the CEO cannot approve the reset of a complainant whose open complaint accuses the CEO', function () {
    secLegacyCeoComplaint($this->victim, $this->w->ceo); // ceo_accused, handled by the Deputy
    $id = h01Request($this, $this->w->hr, $this->victim);

    Sanctum::actingAs($this->w->ceo);
    expect($this->postJson("/api/v1/password-reset-requests/{$id}/approve")->status())->toBeIn([403, 404]); // M-1: see Identity/M1PartyApproverTest

    Sanctum::actingAs($this->w->deputy); // not a party: may approve, and alone sees the one-time password
    expect($this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk()->json('data.temporary_password'))->toBeString();
});

it('H-01 (1): the Deputy CEO cannot approve when they manage a department the complainant accuses', function () {
    $this->w->ops->update(['manager_employee_id' => $this->w->deputy->employee_id]);
    CoreWorld::file($this->victim, [$this->w->ops]); // accused department managed by the Deputy → the Deputy is a party
    $id = h01Request($this, $this->w->hr, $this->victim);

    Sanctum::actingAs($this->w->deputy);
    expect($this->postJson("/api/v1/password-reset-requests/{$id}/approve")->status())->toBeIn([403, 404]); // M-1: invisible (404) is the decided form; see Identity/M1PartyApproverTest
});

it('H-01 (2): the first login after an approved reset shows who requested, who approved and the recent logins', function () {
    $this->call('POST', '/api/v1/auth/login', ['login' => 'NOMAIL-1', 'password' => 'password1'], [], [], ['REMOTE_ADDR' => '10.0.0.5'])->assertOk();
    app('auth')->forgetGuards();

    $id = h01Request($this, $this->w->hr, $this->victim);
    Sanctum::actingAs($this->w->deputy);
    $password = $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertOk()->json('data.temporary_password');
    app('auth')->forgetGuards();

    $token = $this->postJson('/api/v1/auth/login', ['login' => 'NOMAIL-1', 'password' => $password])->assertOk()->json('data.token');
    $notice = $this->withToken((string) $token)->getJson('/api/v1/auth/me')->assertOk()->json('data.security_notice');

    expect($notice['reset_requested_by']['id'] ?? null)->toBe($this->w->hr->id)
        ->and($notice['reset_approved_by']['id'] ?? null)->toBe($this->w->deputy->id)
        ->and(collect($notice['recent_logins'] ?? [])->pluck('ip_address')->all())->toContain('10.0.0.5');
});

it('H-01 (3): creating an employee (which creates the login account) requires an email', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson('/api/v1/employees', [
        'employee_number' => 'E-9001', 'full_name_ar' => 'موظف جديد', 'gender' => 'female',
        'department_id' => Department::factory()->create()->id, 'job_title_id' => JobTitle::factory()->create()->id,
        'hire_date' => '2026-11-01', 'employment_type' => 'permanent',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('H-01 (3) guard: POST /users (system admin accounts) already requires an email', function () {
    Sanctum::actingAs($this->w->ceo);
    $this->postJson('/api/v1/users', ['name' => 'Ops admin', 'roles' => ['system_admin']])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});
