<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lets system_admin create an account without an employee, returning the temporary password once', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));

    $response = $this->postJson('/api/v1/users', ['name' => 'The Owner', 'email' => 'owner@x.test', 'roles' => ['auditor']])
        ->assertCreated()
        ->assertJsonPath('data.user.name', 'The Owner')
        ->assertJsonPath('data.user.email', 'owner@x.test')
        ->assertJsonPath('data.user.roles', ['auditor'])
        ->assertJsonPath('data.user.employee', null)
        ->assertJsonPath('data.user.must_change_password', true)
        ->assertJsonPath('data.user.is_active', true);

    $password = $response->json('data.temporary_password');
    $user = User::query()->where('email', 'owner@x.test')->sole();

    expect(Hash::check($password, $user->password))->toBeTrue()
        ->and($user->employee_id)->toBeNull()
        ->and(AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->sole()->meta)->toBe(['reason' => 'account_created'])
        ->and(AuditLog::query()->where('action', AuditAction::RolesChanged)->sole()->new_values)->toBe(['roles' => ['auditor']])
        ->and(json_encode(AuditLog::all()->toArray()))->not->toContain($password);
});

it('validates the input', function (array $payload, array $errors) {
    Sanctum::actingAs(tap(User::factory()->create(['email' => 'taken@x.test']))->assignRole('system_admin'));

    $this->postJson('/api/v1/users', $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'missing' => [[], ['name', 'email', 'roles']],
    'bad email' => [['name' => 'A', 'email' => 'nope', 'roles' => ['owner']], ['email']],
    'taken email' => [['name' => 'A', 'email' => 'taken@x.test', 'roles' => ['owner']], ['email']],
    'no roles' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => []], ['roles']],
    'unknown role' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => ['king']], ['roles.0']],
    'employee role' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => ['employee']], ['roles.0']],
    'duplicate role' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => ['owner', 'owner']], ['roles.0']],
]);

it('rejects an email already used by an employee, even one without an account', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));
    Employee::factory()->create(['email' => 'staff@x.test']);

    $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'staff@x.test', 'roles' => ['owner']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(User::query()->where('email', 'staff@x.test')->exists())->toBeFalse();
});

it('is forbidden for other roles, including hr', function (string $role) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole($role));

    $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@x.test', 'roles' => ['owner']])->assertForbidden();
})->with(['employee', 'hr', 'administration', 'ceo', 'auditor', 'owner']);

it('requires authentication', function () {
    $this->postJson('/api/v1/users', [])->assertUnauthorized();
});
