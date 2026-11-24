<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (M-1 applied to H-01 approvals; raised by the developer F3 work). The CEO / Deputy who is a PARTY
 * to an open complaint of the account's employee may not approve that employee's no-email reset (H-01). Today the
 * approve flag is false and the endpoint answers 403 — but for an ordinary account the ONLY reason a seat holder can't
 * approve is being a party, so the refusal itself tells the accused that this employee has an open complaint against them
 * (a complaint must never be visible to its party, anywhere).
 * The security review's proposal (needs the owner's confirmation, §9.8): the request is INVISIBLE to a party seat holder, like any
 * record they may not see: absent from their GET password-reset-requests, no notification about it, and approve /
 * reject answer 404 (as for an unknown id). The other seat holder decides it.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\InAppNotification;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Complaints/LegacyCeoComplaintSupport.php'; // V30 (4): complaints against the CEO filed before V30

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $employee = Employee::factory()->inDepartment($this->w->it)->create(['email' => null, 'employee_number' => 'NOMAIL-M1']);
    $this->victim = tap(User::factory()->forEmployee($employee)->create())->assignRole('employee')->refresh();
    $this->victim->forceFill(['last_login_at' => now()->subDay()])->save();
    secLegacyCeoComplaint($this->victim, $this->w->ceo); // the CEO is accused (ceo_accused, handled by the Deputy)
});

it('M-1: a reset request is invisible to the seat holder who is a party (no row, no notice, 404 on approve)', function () {
    Notification::fake();
    Sanctum::actingAs($this->w->hr);
    $id = $this->postJson("/api/v1/users/{$this->victim->id}/temporary-password")->assertStatus(202)->json('data.id');

    Sanctum::actingAs($this->w->ceo);
    expect(collect((array) $this->getJson('/api/v1/password-reset-requests')->assertOk()->json('data'))->pluck('id')->all())
        ->not->toContain($id, 'M-1: the accused CEO sees the reset request of the complainant');
    $this->postJson("/api/v1/password-reset-requests/{$id}/approve")->assertNotFound();
    $this->postJson("/api/v1/password-reset-requests/{$id}/reject", ['note' => 'x'])->assertNotFound();
    expect(Notification::sent($this->w->ceo->fresh(), InAppNotification::class)->filter(
        fn ($n): bool => str_contains((string) json_encode($n), $id) || str_contains((string) json_encode($n), 'password_reset'),
    ))->toBeEmpty('M-1: the accused CEO is notified about the complainant\'s reset request');

    Sanctum::actingAs($this->w->deputy); // the other seat decides
    expect(collect((array) $this->getJson('/api/v1/password-reset-requests')->json('data'))->pluck('id')->all())->toContain($id);
});
