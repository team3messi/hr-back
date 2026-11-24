<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of M-1). Target: tests/Security/Identity/.
 * Fix under review: PasswordResetApproval::hiddenFromParty (PasswordResetApproval.php:46-55), used live by maySee /
 * mayDecide, ListPasswordResetRequests.php:35-37,51-62 and NotifyPasswordResetRequests.php:35-37,58-59.
 * Scenario "the seat holder becomes a party AFTER the request": HR submits → the CEO is notified (not a party yet,
 * notification subject_id = request id, url /password-reset-requests) → the employee then files a complaint naming the
 * CEO → the request vanishes from the CEO's list and approve answers 404, while the CEO's earlier in-app notice still
 * points at it. "A request I was told about disappeared" = "this employee has an open complaint against me".
 * SAFE behaviour (needs the owner/security review call: pinned here as the strict reading of "never sees the request"): once
 * the CEO is a party, nothing the CEO can read references the request (its notice is gone / hidden from GET
 * notifications), OR the request stays listed for the CEO with approve/reject disabled exactly like a request the CEO
 * may not decide for a non-complaint reason. The probe asserts the first reading on the notifications endpoint.
 * Also pinned (should already pass): after filing, the request is absent from the CEO's list and approve → 404.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Complaints/LegacyCeoComplaintSupport.php'; // V30 (4): complaints against the CEO filed before V30

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null, 'employee_number' => 'NOMAIL-M1B']);
    $this->victim = tap(User::factory()->forEmployee($employee)->create())->assignRole('employee')->refresh();
    $this->victim->forceFill(['last_login_at' => now()->subDay()])->save();
});

it('M-1 bypass: the CEO who becomes a party after the request no longer sees it anywhere', function () {
    Sanctum::actingAs($this->w->hr);
    $id = $this->postJson("/api/v1/users/{$this->victim->id}/temporary-password")->assertStatus(202)->json('data.id');

    secLegacyCeoComplaint($this->victim, $this->w->ceo); // filed after the CEO was told

    Sanctum::actingAs($this->w->ceo->fresh());
    expect(collect((array) $this->getJson('/api/v1/password-reset-requests')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertNotFound();

    $notices = $this->getJson('/api/v1/notifications?per_page=100');
    expect($notices->status())->toBe(200, 'setup: notifications endpoint '.$notices->status())
        ->and(str_contains((string) json_encode($notices->json('data')), $id))
        ->toBeFalse('M-1 bypass: the accused CEO still holds a notice about the (now hidden) reset request');
});
