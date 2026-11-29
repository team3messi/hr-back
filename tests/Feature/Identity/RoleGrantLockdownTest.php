<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

/*
| V6: ceo, deputy_ceo, hr and system_admin are granted / removed ONLY by an active CEO, never on one's own
| account; storekeeper by HR (roles.grant_storekeeper), the system admin or the CEO; ceo / deputy_ceo never with hr;
| every sensitive change notifies the CEO and the Deputy CEO (V9).
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = tap(User::factory()->create())->assignRole('system_admin');
    $this->ceo = tap(User::factory()->forEmployee()->create(['email' => 'ceo@x.test']))->assignRole('ceo');
    $this->deputy = tap(User::factory()->forEmployee()->create(['email' => 'deputy@x.test']))->assignRole(['employee', 'deputy_ceo']);
});

function rolesOf(User $user): array
{
    return $user->fresh()->getRoleNames()->sort()->values()->all();
}

it('lets the CEO and the system admin grant or remove the sensitive roles, nobody else (V48)', function (string $role) {
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    // HR and the Deputy never change them.
    foreach ([tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']), $this->deputy] as $other) {
        Sanctum::actingAs($other);
        expect($this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', $role]])->status())->toBeIn([403, 422]);
    }
    expect(rolesOf($target))->toBe(['employee']);

    // The system admin gives them (V48) ...
    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', $role]])->assertOk();
    expect(rolesOf($target))->toBe(collect(['employee', $role])->sort()->values()->all());
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee']])->assertOk();

    // ... and so does the CEO.
    Sanctum::actingAs($this->ceo);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', $role]])->assertOk();
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee']])->assertOk();

    // V39: the system admin creates employee-less accounts too, but only system admin ones (hr needs an employee: 422).
    Sanctum::actingAs($this->admin);
    $created = $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@x.test', 'roles' => [$role]]);
    $role === 'system_admin' ? $created->assertCreated() : $created->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.role_requires_employee'));
})->with(['hr', 'system_admin']);

it('keeps ONE CEO and ONE Deputy CEO; the API may now move a seat once it is vacated (V20, V48)', function () {
    $target = tap(User::factory()->forEmployee()->create(['email' => 'target@x.test']))->assignRole('employee');
    Sanctum::actingAs($this->ceo);

    // A held seat is refused until it is vacated.
    foreach ([['employee', 'ceo'], ['employee', 'deputy_ceo']] as $roles) {
        $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => $roles])->assertUnprocessable();
    }
    expect(rolesOf($target))->toBe(['employee']);

    // The CEO vacates the Deputy seat through the API, then the system admin gives it to another person.
    $this->putJson("/api/v1/users/{$this->deputy->id}/roles", ['roles' => ['employee']])->assertOk();
    expect(rolesOf($this->deputy))->toBe(['employee']);
    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'deputy_ceo']])->assertOk();
    expect(rolesOf($target))->toBe(['deputy_ceo', 'employee']);

    // The server console still works and still refuses a held seat.
    $this->artisan('identity:grant-role', ['email' => 'deputy@x.test', 'role' => 'deputy_ceo'])->assertFailed();
});

it('revokes from the server: audited, announced, never the employee role or the last system admin', function () {
    Event::fake([ProtectedRolesChanged::class]);

    $this->artisan('identity:revoke-role', ['email' => 'ceo@x.test', 'role' => 'ceo'])->assertSuccessful();
    $this->artisan('identity:revoke-role', ['email' => 'ceo@x.test', 'role' => 'ceo'])->assertSuccessful(); // nothing to do
    $this->artisan('identity:revoke-role', ['email' => 'deputy@x.test', 'role' => 'employee'])->assertFailed();
    $this->artisan('identity:revoke-role', ['email' => $this->admin->email, 'role' => 'system_admin'])->assertFailed();
    $this->artisan('identity:revoke-role', ['email' => 'nobody@x.test', 'role' => 'ceo'])->assertFailed();

    expect(rolesOf($this->ceo))->toBe([])
        ->and(rolesOf($this->admin))->toBe(['system_admin']);
    Event::assertDispatchedTimes(ProtectedRolesChanged::class, 1);
    Event::assertDispatched(ProtectedRolesChanged::class, fn (ProtectedRolesChanged $e): bool => $e->userId === $this->ceo->id && $e->removed === ['ceo']);
});

it('never lets anyone change the roles of their own account, not even the CEO (V21: any role)', function () {
    Sanctum::actingAs($this->ceo);
    $this->putJson("/api/v1/users/{$this->ceo->id}/roles", ['roles' => ['employee', 'ceo', 'system_admin']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.no_self_protected_roles'));
    $this->putJson("/api/v1/users/{$this->ceo->id}/roles", [])->assertUnprocessable(); // validation
    expect(rolesOf($this->ceo))->toBe(['ceo']);

    Sanctum::actingAs($this->admin);
    $this->putJson("/api/v1/users/{$this->admin->id}/roles", ['roles' => ['system_admin', 'hr']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.no_self_protected_roles'));
    $this->putJson("/api/v1/users/{$this->admin->id}/roles", ['roles' => ['system_admin', 'storekeeper']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.no_self_protected_roles'));
    expect(rolesOf($this->admin))->toBe(['system_admin']);

    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    Sanctum::actingAs($hr);
    $this->putJson("/api/v1/users/{$hr->id}/roles", ['roles' => ['employee', 'hr', 'storekeeper']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.no_self_protected_roles'));
});

it('never combines the CEO or Deputy CEO role with HR, nor the two seats on one person (API and console)', function () {
    Sanctum::actingAs($this->ceo);
    $this->putJson("/api/v1/users/{$this->deputy->id}/roles", ['roles' => ['employee', 'deputy_ceo', 'ceo']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.executive_roles_combined'));
    $this->artisan('identity:grant-role', ['email' => 'deputy@x.test', 'role' => 'ceo'])->assertFailed();

    $this->putJson("/api/v1/users/{$this->deputy->id}/roles", ['roles' => ['employee', 'deputy_ceo', 'hr']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.roles_combination'));

    $hrUser = tap(User::factory()->forEmployee()->create(['email' => 'hr@x.test']))->assignRole(['employee', 'hr']);
    $this->putJson("/api/v1/users/{$hrUser->id}/roles", ['roles' => ['employee', 'hr', 'ceo']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.roles_combination'));

    $this->artisan('identity:grant-role', ['email' => 'hr@x.test', 'role' => 'ceo'])->assertFailed();
    expect(rolesOf($hrUser))->toBe(['employee', 'hr']);
});

it('lets HR grant and remove ONLY the storekeeper role (V5)', function () {
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($hr);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'storekeeper']])->assertOk();
    expect(rolesOf($target))->toBe(['employee', 'storekeeper']);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee']])->assertOk();
    expect(rolesOf($target))->toBe(['employee']);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.ceo_only_roles'));
    $this->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@x.test', 'roles' => ['storekeeper']])->assertForbidden();
});

it('refuses the role endpoint to users without any role right', function (string $role) {
    // One Deputy CEO only (V20): reuse the seat holder.
    Sanctum::actingAs($role === 'deputy_ceo' ? $this->deputy : tap(User::factory()->forEmployee()->create())->assignRole(['employee', $role]));
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'storekeeper']])->assertForbidden();
})->with(['deputy_ceo', 'storekeeper']);

it('announces every sensitive role change to the CEO and the Deputy CEO, and nothing else (V9)', function () {
    $target = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    Sanctum::actingAs($this->ceo);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();

    expect($this->deputy->notifications()->count())->toBe(1)
        ->and($this->ceo->notifications()->count())->toBe(1)
        ->and($this->admin->notifications()->count())->toBe(0)
        ->and($target->notifications()->count())->toBe(0);

    // A non-sensitive change only is not announced.
    $plain = tap(User::factory()->forEmployee()->create())->assignRole('employee');
    $this->putJson("/api/v1/users/{$plain->id}/roles", ['roles' => ['employee', 'storekeeper']])->assertOk();
    expect($this->deputy->notifications()->count())->toBe(1);
});

it('dispatches the event with the added and removed sensitive roles only', function () {
    Event::fake([ProtectedRolesChanged::class]);
    $target = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'system_admin']);
    Sanctum::actingAs($this->ceo);

    $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();

    Event::assertDispatched(ProtectedRolesChanged::class, fn (ProtectedRolesChanged $e): bool => $e->userId === $target->id
        && $e->added === ['hr'] && $e->removed === ['system_admin'] && $e->actorUserId === $this->ceo->id);
});

it('grants the first CEO from the server console, audited', function () {
    Event::fake([ProtectedRolesChanged::class]);
    $user = User::factory()->forEmployee()->create(['email' => 'boss@x.test']); // a seat needs an employee record
    $this->ceo->syncRoles([]); // no CEO yet (fresh install)

    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'ceo'])->assertSuccessful();
    $this->artisan('identity:grant-role', ['email' => 'ceo@x.test', 'role' => 'ceo'])->assertFailed(); // the seat is taken
    $this->artisan('identity:grant-role', ['email' => 'nobody@x.test', 'role' => 'ceo'])->assertFailed();
    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'king'])->assertFailed();
    $this->artisan('identity:grant-role', ['email' => 'boss@x.test', 'role' => 'owner'])->assertFailed(); // removed role

    expect($user->fresh()->hasRole('ceo'))->toBeTrue()
        ->and(AuditLog::query()->where('action', AuditAction::RolesChanged)->where('subject_id', $user->id)->sole()->meta)->toBe(['via' => 'console']);
    Event::assertDispatched(ProtectedRolesChanged::class);
});

describe('seats belong to a person; accounts without an employee hold only system_admin (review fix)', function () {
    it('refuses a seat to an inactive or terminated employee\'s account and any non-admin role to an employee-less one', function () {
        $this->artisan('identity:revoke-role', ['email' => 'deputy@x.test', 'role' => 'deputy_ceo'])->assertSuccessful();
        $inactive = tap(User::factory()->forEmployee(Employee::factory()->terminated()->create())->create(['email' => 'gone@x.test']))->assignRole('employee');
        $lone = tap(User::factory()->create(['email' => 'lone@x.test']))->assignRole('system_admin');

        // Seats move on the server only (H-02); there too a seat needs an active, employee-linked account.
        $this->artisan('identity:grant-role', ['email' => 'gone@x.test', 'role' => 'deputy_ceo'])
            ->expectsOutputToContain(__('identity.executive_requires_employee'))->assertFailed();
        $this->artisan('identity:grant-role', ['email' => 'lone@x.test', 'role' => 'deputy_ceo'])
            ->expectsOutputToContain(__('identity.admin_combination'))->assertFailed(); // H-20
        User::factory()->create(['email' => 'bare@x.test']);
        $this->artisan('identity:grant-role', ['email' => 'bare@x.test', 'role' => 'deputy_ceo'])
            ->expectsOutputToContain(__('identity.role_requires_employee'))->assertFailed();
        expect(rolesOf($inactive))->toBe(['employee']);

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/v1/users/{$lone->id}/roles", ['roles' => ['system_admin', 'storekeeper']])
            ->assertUnprocessable(); // no puppet storekeeper on an employee-less account
        expect(rolesOf($lone))->toBe(['system_admin']);
    });

    it('never puts storekeeper on a sensitive account', function () {
        $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
        $keeper = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'storekeeper']);

        Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr'])); // grant_storekeeper
        $this->putJson("/api/v1/users/{$this->deputy->id}/roles", ['roles' => ['employee', 'deputy_ceo', 'storekeeper']])
            ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.storekeeper_on_sensitive'));
        $this->putJson("/api/v1/users/{$hr->id}/roles", ['roles' => ['employee', 'hr', 'storekeeper']])
            ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.storekeeper_on_sensitive'));

        Sanctum::actingAs($this->ceo); // promoting a storekeeper to HR: remove storekeeper in the same change
        $this->putJson("/api/v1/users/{$keeper->id}/roles", ['roles' => ['employee', 'storekeeper', 'hr']])
            ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.storekeeper_on_sensitive'));
        $this->putJson("/api/v1/users/{$keeper->id}/roles", ['roles' => ['employee', 'hr']])->assertOk();
    });

    it('maps the database seat rules to 422s (holder employee link locked)', function () {
        $holder = $this->deputy;

        expect(fn () => RoleGrantGuard::assign(fn () => DB::table('users')->where('id', $holder->id)->update(['employee_id' => null])))
            ->toThrow(ValidationException::class, __('identity.executive_holder_employee_locked'));
        expect($holder->fresh()->employee_id)->not->toBeNull();
    });
});
