<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lists accounts for hr and system_admin without exposing passwords', function (string $role) {
    Sanctum::actingAs(tap((in_array($role, ['ceo', 'deputy_ceo'], true) ? User::factory()->forEmployee() : User::factory())->create(['name' => 'Actor']))->assignRole($role));
    User::factory()->count(2)->create();

    $this->getJson('/api/v1/users')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonMissingPath('data.0.password')
        ->assertJsonStructure(['data' => [['id', 'name', 'email', 'is_active', 'must_change_password', 'last_login_at', 'roles', 'employee']]]);
})->with(['hr', 'system_admin']);

it('searches by name, email and employee number', function () {
    Sanctum::actingAs(tap(User::factory()->create(['name' => 'Admin', 'email' => 'admin@x.test']))->assignRole('system_admin'));
    $byName = User::factory()->create(['name' => 'Zainab Kareem']);
    $byEmail = User::factory()->create(['email' => 'unique.mail@x.test']);
    $byNumber = User::factory()->forEmployee(Employee::factory()->create(['employee_number' => 'E77777']))->create();

    expect($this->getJson('/api/v1/users?search=zainab')->json('data.*.id'))->toBe([$byName->id])
        ->and($this->getJson('/api/v1/users?search=UNIQUE.mail')->json('data.*.id'))->toBe([$byEmail->id])
        ->and($this->getJson('/api/v1/users?search=E777')->json('data.*.id'))->toBe([$byNumber->id])
        ->and($this->getJson('/api/v1/users?search=100%25')->json('data'))->toBe([]);
});

it('filters by role and by active state', function () {
    $admin = tap(User::factory()->create())->assignRole('system_admin');
    Sanctum::actingAs($admin);
    $hr = tap(User::factory()->create())->assignRole('hr');
    $disabled = User::factory()->inactive()->create();

    expect($this->getJson('/api/v1/users?role=hr')->json('data.*.id'))->toBe([$hr->id])
        ->and($this->getJson('/api/v1/users?is_active=0')->json('data.*.id'))->toBe([$disabled->id])
        ->and($this->getJson('/api/v1/users?is_active=1')->json('data.*.id'))->toEqualCanonicalizing([$admin->id, $hr->id]);
});

it('paginates with per_page up to 100', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    User::factory()->count(3)->create();

    $this->getJson('/api/v1/users?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 4);
    $this->getJson('/api/v1/users?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

it('validates the filters', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));

    $this->getJson('/api/v1/users?role=king&is_active=maybe')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['role', 'is_active']);
});

it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole($role));

    $this->getJson('/api/v1/users')->assertForbidden();
})->with(['employee', 'storekeeper']);

it('V24: the CEO and the Deputy read the whole list, in the executive view (read-only, no password-change flag)', function (string $role) {
    $others = User::factory()->count(2)->create();
    Sanctum::actingAs(tap(User::factory()->forEmployee()->create())->assignRole(['employee', $role]));

    $rows = collect($this->getJson('/api/v1/users?per_page=100')->assertOk()->json('data'));

    expect($rows->pluck('id')->all())->toContain($others[0]->id, $others[1]->id)
        // V48: the CEO manages accounts (full view); the Deputy keeps the read-only executive view.
        ->and($rows->pluck('view')->unique()->values()->all())->toBe([$role === 'ceo' ? 'full' : 'executive']);
    foreach ($role === 'ceo' ? [] : $rows as $row) {
        expect($row)->not->toHaveKeys(['must_change_password', 'created_at'])
            ->and($row)->toHaveKeys(['name', 'employee']);
    }
})->with(['ceo', 'deputy_ceo']);

it('requires authentication and a usable account', function () {
    $this->getJson('/api/v1/users')->assertUnauthorized();

    Sanctum::actingAs(tap(User::factory()->inactive()->create())->assignRole('hr'));
    $this->getJson('/api/v1/users')->assertForbidden()->assertJsonPath('code', 'account_disabled'); // V36: only a disabled account is unusable
});
