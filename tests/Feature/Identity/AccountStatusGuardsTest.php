<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Actions\TerminateEmployee;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Actions\SetAccountActive;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AccountAuthority;
use Modules\Identity\Services\RoleGrantGuard;

/*
| Guards around closing accounts (worker 4): employee termination goes through the account rules, the last active
| owner is kept, and every check is re-done on the LOCKED rows (actor still active, the target's current roles).
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-21 10:00:00');
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    // V20: exactly one CEO and one Deputy CEO.
    $this->ceo = agEmployeeAccount('ceo');
    $this->deputy = agEmployeeAccount('deputy_ceo');
});

function agEmployeeAccount(string ...$roles): User
{
    return tap(User::factory()->forEmployee(Employee::factory()->create(['hire_date' => '2020-01-01']))->create())->assignRole(['employee', ...$roles]);
}

function agTerminate(User $account, ?User $actor): void
{
    app(TerminateEmployee::class)->handle($account->employee()->firstOrFail(), '2026-11-20', 'Resigned', $actor);
}

describe('termination closes the account through the account rules', function () {
    it('closes an ordinary account: inactive, every token revoked', function () {
        $staff = agEmployeeAccount();
        $staff->createToken('phone');

        agTerminate($staff, $this->hr);

        expect($staff->refresh()->is_active)->toBeFalse()
            ->and($staff->tokens()->count())->toBe(0)
            ->and(RefreshToken::query()->where('user_id', $staff->id)->whereNull('revoked_at')->count())->toBe(0);
    });

    it('follows V7 when terminating a sensitive account; HR is refused and nothing changes', function (string $role, string $allowed) {
        $protected = match ($role) {
            'ceo' => $this->ceo,
            'deputy_ceo' => $this->deputy,
            default => agEmployeeAccount($role),
        };

        expect(fn () => agTerminate($protected, $this->hr))->toThrow(AuthorizationException::class);
        expect($protected->refresh()->is_active)->toBeTrue()
            ->and($protected->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Active); // the whole termination rolled back

        // Through the API HR only submits a pending request for the CEO / Deputy (V19); nothing is closed yet.
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/employees/{$protected->employee_id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'x'])->assertStatus(202);
        expect($protected->refresh()->is_active)->toBeTrue();

        Event::fake([AccountStatusChanged::class]);
        agTerminate($protected, $this->{$allowed});
        expect($protected->refresh()->is_active)->toBeFalse();
        Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $protected->id && in_array($role, $e->protectedRoles, true));
    })->with([
        'the CEO by the Deputy' => ['ceo', 'deputy'],
        'the Deputy by the CEO' => ['deputy_ceo', 'ceo'],
        'an HR colleague by the CEO' => ['hr', 'ceo'],
        'an HR colleague by the Deputy' => ['hr', 'deputy'],
    ]);

    it('never terminates the last active system admin', function () {
        $onlyAdmin = agEmployeeAccount('system_admin');

        expect(fn () => agTerminate($onlyAdmin, $this->ceo))->toThrow(ValidationException::class);
        expect($onlyAdmin->refresh()->is_active)->toBeTrue()
            ->and($onlyAdmin->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Active);

        tap(User::factory()->create())->assignRole('system_admin');
        agTerminate($onlyAdmin, $this->ceo);
        expect($onlyAdmin->refresh()->is_active)->toBeFalse();
    });

    it('sends the protected-role notice when a protected account is closed by termination', function () {
        Event::fake([AccountStatusChanged::class]);
        $deputy = $this->deputy;

        agTerminate($deputy, $this->ceo);

        Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $deputy->id && ! $e->active && $e->actorUserId === $this->ceo->id);
    });
});

describe('termination edge cases', function () {
    it('never lets anyone terminate their own employee record (it would close their own account for good)', function () {
        expect(fn () => agTerminate($this->hr, $this->hr))->toThrow(AuthorizationException::class);
        expect($this->hr->refresh()->is_active)->toBeTrue()
            ->and($this->hr->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Active);

        // Through the API: 403 before validation (an empty payload is not even validated).
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/employees/{$this->hr->employee_id}/terminate", [])->assertForbidden();
        $this->postJson("/api/v1/employees/{$this->hr->employee_id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'x'])->assertForbidden();
        expect($this->hr->refresh()->is_active)->toBeTrue();
    });

    it('still revokes every token when the account was already disabled', function () {
        $staff = agEmployeeAccount();
        $staff->update(['is_active' => false]);
        $staff->createToken('stale');

        agTerminate($staff, $this->hr);

        expect($staff->tokens()->count())->toBe(0);
    });

    it('closes an ordinary account without an actor (console / queue), but never a sensitive one', function () {
        $staff = agEmployeeAccount();
        agTerminate($staff, null);
        expect($staff->refresh()->is_active)->toBeFalse();

        expect(fn () => agTerminate($this->ceo, null))->toThrow(AuthorizationException::class);
    });
});

describe('the vacant seat and the locked re-checks', function () {
    it('lets the Deputy disable the one CEO (V20: no last-CEO guard); the seat stays held but VACANT', function () {
        app(SetAccountActive::class)->handle($this->ceo, false, $this->deputy);

        expect($this->ceo->refresh()->is_active)->toBeFalse()
            ->and(DB::table('executive_seats')->where('seat', 'ceo')->value('user_uuid'))->toBe($this->ceo->id)
            ->and(RoleGrantGuard::isActiveCeo($this->ceo))->toBeFalse()
            ->and(AccountAuthority::may($this->ceo, $this->deputy))->toBeFalse(); // nobody acts in the seat
    });

    it('serializes a CEO and Deputy acting on each other: the second request finds its actor inactive', function () {
        $staleDeputy = clone $this->deputy;

        app(SetAccountActive::class)->handle($this->deputy, false, $this->ceo);           // the CEO disables the Deputy
        expect(fn () => app(SetAccountActive::class)->handle($this->ceo, false, $staleDeputy)) // the Deputy, now inactive
            ->toThrow(AuthorizationException::class);

        expect($this->ceo->refresh()->is_active)->toBeTrue();
    });

    it('re-checks the actor is still active inside the lock', function () {
        $staff = agEmployeeAccount();
        $staleHr = clone $this->hr;
        $this->hr->update(['is_active' => false]); // deactivated meanwhile; the request still holds the old copy

        expect(fn () => app(SetAccountActive::class)->handle($staff, false, $staleHr))->toThrow(AuthorizationException::class);
        expect($staff->refresh()->is_active)->toBeTrue();
    });

    it('re-checks the role rules on the locked target: a just-promoted HR colleague is out of HR\'s reach', function () {
        $target = agEmployeeAccount();
        $stale = clone $target;      // what the policy saw before the transaction
        $target->assignRole('hr');   // promoted meanwhile

        expect(fn () => app(SetAccountActive::class)->handle($stale, false, $this->hr))->toThrow(AuthorizationException::class);
        expect($target->refresh()->is_active)->toBeTrue();
    });
});
