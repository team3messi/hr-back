<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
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
    Sanctum::actingAs(tap((in_array($role, ['ceo', 'deputy_ceo'], true) ? User::factory()->forEmployee() : User::factory())->create())->assignRole($role));
    $employeeAccount = User::factory()->forEmployee()->create();
    $plainAccount = User::factory()->create();

    $this->postJson("/api/v1/users/{$employeeAccount->id}/temporary-password")->assertForbidden();
    $this->postJson("/api/v1/users/{$plainAccount->id}/temporary-password")->assertForbidden();
})->with(['employee', 'ceo', 'deputy_ceo', 'storekeeper']);

it('returns 404 for an unknown user', function () {
    Sanctum::actingAs(tap(User::factory()->create())->assignRole('hr'));

    $this->postJson('/api/v1/users/0195f2a0-0000-7000-8000-000000000000/temporary-password')->assertNotFound();
});

it('requires authentication', function () {
    $target = User::factory()->create();

    $this->postJson("/api/v1/users/{$target->id}/temporary-password")->assertUnauthorized();
});

it('follows V7 for sensitive accounts: nobody can take over the CEO, the Deputy, HR or the system admin (Phase 9)', function () {
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $hr2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $admin = tap(User::factory()->create())->assignRole('system_admin');
    $admin2 = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'system_admin']);
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $reset = fn (User $actor, User $target) => $this->actingAs($actor, 'sanctum')->postJson("/api/v1/users/{$target->id}/temporary-password")->status();

    // The H1 takeover paths are closed.
    expect($reset($hr, $ceo))->toBe(403)
        ->and($reset($hr, $admin2))->toBe(403)
        ->and($reset($hr, $hr2))->toBe(403)
        ->and($reset($admin, $deputy))->toBe(403)
        ->and($reset($admin, $admin2))->toBe(403)
        ->and($reset($ceo, $ceo))->toBe(403);

    // V7: the CEO's account by the Deputy, the Deputy's by the CEO, HR / system admin by either.
    // (A reset forces a password change before anything else, so each actor acts before being reset.)
    expect($reset($ceo, $hr2))->toBe(200)
        ->and($reset($deputy, $admin2))->toBe(200)
        ->and($reset($deputy, $ceo))->toBe(200);

    $ceo->refresh()->forceFill(['must_change_password' => false])->save(); // the CEO has set their new password
    expect($reset($ceo, $deputy))->toBe(200);
});

it('tells the CEO and the Deputy CEO when a sensitive account gets a temporary password (V9)', function () {
    $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
    $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
    $hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $staff = User::factory()->forEmployee()->create();

    Sanctum::actingAs($ceo);
    $this->postJson("/api/v1/users/{$hr->id}/temporary-password")->assertOk();
    Sanctum::actingAs($hr);
    $this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertOk(); // ordinary: no notice

    expect($deputy->notifications()->where('type', 'identity.sensitive_password_issued')->count())->toBe(1)
        ->and($ceo->notifications()->where('type', 'identity.sensitive_password_issued')->count())->toBe(1)
        ->and($hr->notifications()->count())->toBe(0);
});

describe('sensitive accounts never get a readable password (review fix, two-person rule)', function () {
    it('emails a reset link to the account itself instead: 200 {sent: true}, no password, the password unchanged', function () {
        Notification::fake();
        $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
        $deputy = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'deputy_ceo']);
        $hash = $deputy->password;

        Sanctum::actingAs($ceo);
        $response = $this->postJson("/api/v1/users/{$deputy->id}/temporary-password")->assertOk()->assertExactJson(['data' => ['sent' => true]]);

        expect(json_encode($response->json()))->not->toContain('temporary_password')
            ->and($deputy->fresh()->password)->toBe($hash)
            ->and($deputy->fresh()->must_change_password)->toBeFalse();
        Notification::assertSentTo($deputy, ResetPassword::class);
        Notification::assertNotSentTo($ceo, ResetPassword::class);
    });

    it('refuses (422) a sensitive account without an email address; ordinary accounts still get a password', function () {
        Notification::fake();
        $ceo = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'ceo']);
        $hr = tap(User::factory()->forEmployee()->create(['email' => null]))->assignRole(['employee', 'hr']);
        $staff = tap(User::factory()->forEmployee()->create())->assignRole('employee');

        Sanctum::actingAs($ceo);
        $this->postJson("/api/v1/users/{$hr->id}/temporary-password")
            ->assertUnprocessable()->assertJsonPath('errors.user.0', __('identity.reset_link_needs_email'));

        Sanctum::actingAs($hrManager = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']));
        expect($this->postJson("/api/v1/users/{$staff->id}/temporary-password")->assertOk()->json('data.temporary_password'))->toBeString();
    });
});
