<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

it('lets hr issue a temporary password for an employee account', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    $target = User::factory()->forEmployee()->create();
    $target->createToken('a');

    $response = $this->postJson("/api/v1/users/{$target->id}/temporary-password")
        ->assertOk()
        ->assertJsonPath('data.user.id', $target->id)
        ->assertJsonPath('data.user.must_change_password', true);

    $password = $response->json('data.temporary_password');
    $target->refresh();

    expect(Hash::check($password, $target->password))->toBeTrue()
        ->and($target->must_change_password)->toBeTrue()
        ->and($target->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', AuditAction::TemporaryPasswordIssued)->sole()->subject_id)->toBe($target->id)
        ->and(json_encode(AuditLog::all()->toArray()))->not->toContain($password);
});

it('lets system_admin issue a temporary password for an account without an employee', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));
    $target = User::factory()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertOk();
});

it('keeps a disabled account disabled', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));
    $target = User::factory()->forEmployee()->inactive()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertOk()->assertJsonPath('data.user.is_active', false);
});

it('forbids hr for accounts without an employee and system_admin for employee accounts', function () {
    $hr = tap(User::factory()->create())->assignRole('hr');
    $admin = tap(User::factory()->create())->assignRole('system_admin');

    Sanctum::actingAs($hr);
    $this->postJson('/api/v1/users/'.User::factory()->create()->id.'/temporary-password')->assertForbidden();

    Sanctum::actingAs($admin);
    $this->postJson('/api/v1/users/'.User::factory()->forEmployee()->create()->id.'/temporary-password')->assertForbidden();
});

it('is forbidden for other roles', function (string $role) {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole($role));
    $employeeAccount = User::factory()->forEmployee()->create();
    $plainAccount = User::factory()->create();

    $this->postJson("/api/v1/users/{$employeeAccount->id}/temporary-password")->assertForbidden();
    $this->postJson("/api/v1/users/{$plainAccount->id}/temporary-password")->assertForbidden();
})->with(['employee', 'administration', 'ceo', 'auditor', 'owner']);

it('returns 404 for an unknown user', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));

    $this->postJson('/api/v1/users/0195f2a0-0000-7000-8000-000000000000/temporary-password')->assertNotFound();
});

it('requires authentication', function () {
    $target = User::factory()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertUnauthorized();
});
