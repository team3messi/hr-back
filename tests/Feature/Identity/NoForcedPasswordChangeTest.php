<?php

declare(strict_types=1);

/*
 * V36 (client, 2026-11-25): no forced password change at first sign-in. must_change_password is never set and never
 * read; what it used to mark is now read from the audit log ("the holder set a password of their own"):
 *  - H-01: a readable temporary password only for a brand-new account (never signed in, its password issued by the
 *    system, never set its own);
 *  - the H-01 security notice after an approved reset shows until the holder sets their own password.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Actions\CreateEmployeeAccount;
use Modules\Identity\Actions\IssueTemporaryPassword;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\SecurityNotice;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

it('lets a new employee account work at once with the password it was given', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $account = app(CreateEmployeeAccount::class)->handle(Employee::factory()->create(), 'new.hire@company.test');

    expect($account['user']->fresh()?->must_change_password)->toBeFalse();
    $this->postJson('/api/v1/auth/login', ['login' => 'new.hire@company.test', 'password' => $account['temporary_password']])
        ->assertOk()->assertJsonPath('data.user.must_change_password', false);
    Sanctum::actingAs($account['user']->fresh() ?? $account['user']);
    $this->getJson('/api/v1/me/profile')->assertOk();
});

it('H-01: an account the system gave a password is brand new until it signs in or sets its own', function (string $event) {
    $user = User::factory()->create(['last_login_at' => null]);
    app(AuditLogger::class)->record(AuditAction::TemporaryPasswordIssued, $user, meta: ['reason' => 'account_created']);
    expect(IssueTemporaryPassword::isBrandNew($user))->toBeTrue();

    match ($event) {
        'signed in' => $user->forceFill(['last_login_at' => now()])->save(),
        'login row only' => app(AuditLogger::class)->record(AuditAction::LoginSucceeded, $user, actorUserId: $user->id),
        'changed it' => app(AuditLogger::class)->record(AuditAction::PasswordChanged, $user, actorUserId: $user->id),
        'reset link' => app(AuditLogger::class)->record(AuditAction::PasswordReset, $user, actorUserId: $user->id),
    };

    expect(IssueTemporaryPassword::isBrandNew($user->fresh() ?? $user))->toBeFalse();
})->with(['signed in', 'login row only', 'changed it', 'reset link']);

it('H-01: an account whose password the system never issued is never brand new (no readable password for HR)', function () {
    $user = User::factory()->create(['last_login_at' => null]);

    expect(IssueTemporaryPassword::isBrandNew($user))->toBeFalse();
});

it('shows the security notice after an approved reset until the holder sets their own password', function () {
    $this->travelTo('2026-11-25 10:00:00');
    $user = User::factory()->create(['email' => null]);
    $approver = User::factory()->create();
    PasswordResetRequest::query()->forceCreate([
        'user_id' => $user->id, 'requested_by_user_id' => $approver->id, 'kind' => PasswordResetRequestKind::Reset,
        'status' => PasswordResetRequestStatus::Approved, 'decided_by_user_id' => $approver->id, 'decided_at' => Carbon::now(),
    ]);
    app(AuditLogger::class)->record(AuditAction::PasswordChanged, $user, actorUserId: $user->id); // same moment: before it

    expect(SecurityNotice::for($user))->not->toBeNull();

    $this->travel(2)->minutes();
    app(AuditLogger::class)->record(AuditAction::PasswordChanged, $user, actorUserId: $user->id);

    expect(SecurityNotice::for($user))->toBeNull();
});
