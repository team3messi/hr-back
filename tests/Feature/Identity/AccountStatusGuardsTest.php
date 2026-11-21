<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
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

/*
| Guards around closing accounts (worker 4): employee termination goes through the account rules, the last active
| owner is kept, and every check is re-done on the LOCKED rows (actor still active, the target's current roles).
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-21 10:00:00');
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->owner = tap(User::factory()->create())->assignRole('owner');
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

    it('lets only an active owner terminate the CEO (or an employee-owner); HR is refused and nothing changes', function (string $role) {
        $protected = agEmployeeAccount($role);

        expect(fn () => agTerminate($protected, $this->hr))->toThrow(AuthorizationException::class);
        expect($protected->refresh()->is_active)->toBeTrue()
            ->and($protected->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Active); // the whole termination rolled back

        // Through the API too (the actor comes from the signed-in user).
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/employees/{$protected->employee_id}/terminate", ['terminated_at' => '2026-11-20', 'termination_reason' => 'x'])->assertForbidden();

        Event::fake([AccountStatusChanged::class]);
        if ($role === 'owner') {
            $this->owner->assignRole('owner'); // a second active owner remains
        }
        agTerminate($protected, $this->owner);
        expect($protected->refresh()->is_active)->toBeFalse();
        Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $protected->id && in_array($role, $e->protectedRoles, true));
    })->with(['ceo' => ['ceo'], 'owner' => ['owner']]);

    it('never terminates the last active system admin', function () {
        $onlyAdmin = agEmployeeAccount('system_admin');

        expect(fn () => agTerminate($onlyAdmin, $this->hr))->toThrow(ValidationException::class);
        expect($onlyAdmin->refresh()->is_active)->toBeTrue()
            ->and($onlyAdmin->employee()->firstOrFail()->status)->toBe(EmployeeStatus::Active);

        tap(User::factory()->create())->assignRole('system_admin');
        agTerminate($onlyAdmin, $this->hr);
        expect($onlyAdmin->refresh()->is_active)->toBeFalse();
    });

    it('sends the protected-role notice when a protected account is closed by termination', function () {
        Event::fake([AccountStatusChanged::class]);
        $deputy = agEmployeeAccount('deputy_ceo');

        agTerminate($deputy, $this->hr);

        Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $deputy->id && ! $e->active && $e->actorUserId === $this->hr->id);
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

    it('lets an owner terminate another employee-owner while another owner stays active, and notifies', function () {
        Event::fake([AccountStatusChanged::class]);
        $employeeOwner = agEmployeeAccount('owner');

        agTerminate($employeeOwner, $this->owner);

        expect($employeeOwner->refresh()->is_active)->toBeFalse();
        Event::assertDispatched(AccountStatusChanged::class, fn (AccountStatusChanged $e) => $e->userId === $employeeOwner->id && $e->protectedRoles === ['owner'] && $e->actorUserId === $this->owner->id);
    });

    it('closes an ordinary account without an actor (console / queue), but never a protected ceo / owner one', function () {
        $staff = agEmployeeAccount();
        agTerminate($staff, null);
        expect($staff->refresh()->is_active)->toBeFalse();

        $ceo = agEmployeeAccount('ceo');
        expect(fn () => agTerminate($ceo, null))->toThrow(AuthorizationException::class);
    });
});

describe('the last owner and the locked re-checks', function () {
    it('can\'t lose every owner when two owners deactivate each other (the race is serialized by the locks)', function () {
        $second = tap(User::factory()->create())->assignRole('owner');
        $staleSecond = clone $second; // B's request was authorized before A's deactivation committed

        app(SetAccountActive::class)->handle($second, false, $this->owner);           // A deactivates B
        expect(fn () => app(SetAccountActive::class)->handle($this->owner, false, $staleSecond)) // B, now inactive, tries A
            ->toThrow(AuthorizationException::class);

        expect($this->owner->refresh()->is_active)->toBeTrue()
            ->and(User::query()->role('owner')->where('is_active', true)->count())->toBe(1);
    });

    it('re-checks the actor is still active inside the lock', function () {
        $staff = agEmployeeAccount();
        $staleHr = clone $this->hr;
        $this->hr->update(['is_active' => false]); // deactivated meanwhile; the request still holds the old copy

        expect(fn () => app(SetAccountActive::class)->handle($staff, false, $staleHr))->toThrow(AuthorizationException::class);
        expect($staff->refresh()->is_active)->toBeTrue();
    });

    it('re-checks the role rules on the locked target: a just-promoted CEO is out of HR\'s reach', function () {
        $target = agEmployeeAccount();
        $stale = clone $target;      // what the policy saw before the transaction
        $target->assignRole('ceo');  // promoted meanwhile

        expect(fn () => app(SetAccountActive::class)->handle($stale, false, $this->hr))->toThrow(AuthorizationException::class);
        expect($target->refresh()->is_active)->toBeTrue();
    });
});
