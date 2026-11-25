<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

/*
| POST users (review fix): accounts without an employee record hold ONLY system_admin, created by an ACTIVE CEO;
| no password in the answer, a reset link goes to the new account's own address.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->ceo = tap(User::factory()->forEmployee()->create(['email' => 'taken@x.test']))->assignRole(['employee', 'ceo']);
});

it('lets the CEO create a system admin account: 201, no password in the body, a reset link mailed to it', function () {
    Notification::fake();
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    Sanctum::actingAs($this->ceo);

    $response = $this->postJson('/api/v1/users', ['name' => 'Second Admin', 'email' => 'admin2@x.test', 'roles' => ['system_admin']])
        ->assertCreated()
        // The CEO has no full-view right: the executive view (V24: name, login, roles, active flag, last login, HR record).
        ->assertJsonPath('data.view', 'executive')
        ->assertJsonPath('data.email', 'admin2@x.test')
        ->assertJsonPath('data.roles', ['system_admin'])
        ->assertJsonPath('data.employee', null)
        ->assertJsonMissingPath('data.must_change_password')
        ->assertJsonPath('meta.reset_link_sent', true);

    expect($response->json())->not->toHaveKey('data.temporary_password')
        // F3: `abilities.temporary_password` is a flag name, not a password; nothing else may mention one.
        ->and(json_encode(Arr::except($response->json(), 'data.abilities')))->not->toContain('temporary_password');

    $user = User::query()->where('email', 'admin2@x.test')->sole();
    Notification::assertSentTo($user, ResetPassword::class);
    expect($user->employee_id)->toBeNull()
        ->and($user->must_change_password)->toBeFalse() // V36
        ->and(AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->sole()->meta)->toBe(['reason' => 'account_created_reset_link_sent'])
        ->and(AuditLog::query()->where('action', AuditAction::RolesChanged)->sole()->new_values)->toBe(['roles' => ['system_admin']]);
    Notification::assertSentTo($deputy, InAppNotification::class); // V9
});

it('refuses the CEO any other role on an account without an employee (422)', function (array $roles) {
    Sanctum::actingAs($this->ceo);

    $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@x.test', 'roles' => $roles])
        ->assertUnprocessable()->assertJsonPath('errors.roles.0', __('identity.role_requires_employee'));

    expect(User::query()->where('email', 'a@x.test')->exists())->toBeFalse();
})->with([[['storekeeper']], [['hr']], [['system_admin', 'storekeeper']]]);

it('validates the input', function (array $payload, array $errors) {
    Sanctum::actingAs($this->ceo);

    $this->postJson('/api/v1/users', $payload)->assertUnprocessable()->assertJsonValidationErrors($errors);
})->with([
    'missing' => [[], ['name', 'email', 'roles']],
    'bad email' => [['name' => 'A', 'email' => 'nope', 'roles' => ['system_admin']], ['email']],
    'taken email' => [['name' => 'A', 'email' => 'taken@x.test', 'roles' => ['system_admin']], ['email']],
    'no roles' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => []], ['roles']],
    'unknown role' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => ['king']], ['roles.0']],
    'employee role' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => ['employee']], ['roles.0']],
    'duplicate role' => [['name' => 'A', 'email' => 'a@x.test', 'roles' => ['system_admin', 'system_admin']], ['roles.0']],
]);

it('rejects an email already used by an employee, even one without an account', function () {
    Sanctum::actingAs($this->ceo);
    Employee::factory()->create(['email' => 'staff@x.test']);

    $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'staff@x.test', 'roles' => ['system_admin']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(User::query()->where('email', 'staff@x.test')->exists())->toBeFalse();
});

it('is forbidden to everyone but an active CEO, the system admin included', function (string $role) {
    $actor = $role === 'deputy_ceo'
        ? User::factory()->forEmployee()->create()
        : User::factory()->create();
    Sanctum::actingAs(tap($actor)->assignRole($role));

    $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@x.test', 'roles' => ['system_admin']])->assertForbidden();
})->with(['system_admin', 'employee', 'hr', 'deputy_ceo', 'storekeeper']);

it('is forbidden to a disabled CEO', function () {
    $this->ceo->update(['is_active' => false]);
    Sanctum::actingAs($this->ceo->fresh());

    $this->postJson('/api/v1/users', ['name' => 'A', 'email' => 'a@x.test', 'roles' => ['system_admin']])->assertForbidden();
});

it('requires authentication', function () {
    $this->postJson('/api/v1/users', [])->assertUnauthorized();
});
