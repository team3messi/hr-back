<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC: H-29 (owner): "for SENSITIVE accounts without an email the approval path is refused
 * (they get an email via the server command)." Scenario: a legacy HR member account has no email; the CEO (V7 actor for
 * hr accounts) asks for a reset → today a pending approval request is created and the Deputy then receives a readable
 * one-time password for an HR account. Safe: 422, no request row, no password; the email is set with the server command.
 * Written from docs/security/audit-2026-11.md only.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

it('H-29: a reset of a SENSITIVE account without an email is refused (no approval request, no password)', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $employee = Employee::factory()->inDepartment($w->hrd)->create(['email' => null]);
    $hrNoMail = tap(User::factory()->forEmployee($employee)->create())->assignRole(['employee', 'hr'])->refresh();
    $hrNoMail->forceFill(['last_login_at' => now()->subDay()])->save();
    expect($hrNoMail->email)->toBeNull();

    Sanctum::actingAs($w->ceo);
    $r = $this->postJson("/api/v1/users/{$hrNoMail->id}/temporary-password");

    expect($r->status())->toBe(422, 'H-29: got '.$r->status())
        ->and($r->json('data.temporary_password'))->toBeNull()
        ->and(Schema::hasTable('password_reset_requests') ? DB::table('password_reset_requests')->where('user_id', $hrNoMail->id)->count() : 0)->toBe(0);
});
