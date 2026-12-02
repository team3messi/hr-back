<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();
});

/** A user (password "password") with an employee record carrying the same email. */
function emailOwner(Role $role = Role::Employee): User
{
    $employee = Employee::factory()->create(['email' => fake()->unique()->userName().'.'.str()->random(6).'@owner.test']);
    $user = User::factory()->forEmployee($employee)->create(['email' => $employee->email, 'password' => 'password']);
    $user->assignRole($role->value);

    return $user;
}

describe('POST auth/change-email', function () {
    it('applies at once without an email service, on the account and the record, and keeps this device signed in', function (Role $role) {
        config(['hr.mail.enabled' => false]);
        $user = emailOwner($role);
        $user->createToken('other-device');
        actingAsUser($user);

        $response = $this->postJson('/api/v1/auth/change-email', ['email' => '  New.Address@Example.com ', 'current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.status', 'applied');

        expect($user->refresh()->email)->toBe('new.address@example.com')
            ->and($user->employee->refresh()->email)->toBe('new.address@example.com')
            ->and($response->json('data.token'))->toBeString()
            ->and($user->tokens()->count())->toBe(1) // every other session ended, this device got a new one
            ->and(RefreshToken::query()->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(1);
        $response->assertCookie('hr_refresh_token', null, false);
    })->with(['employee' => [Role::Employee], 'hr (sensitive)' => [Role::Hr], 'system admin (sensitive)' => [Role::SystemAdmin]]);

    it('waits for the link to the new address when the email service is on', function () {
        config(['hr.mail.enabled' => true]);
        $user = emailOwner();
        $old = $user->email;
        actingAsUser($user);

        $this->postJson('/api/v1/auth/change-email', ['email' => 'next@example.com', 'current_password' => 'password'])
            ->assertOk()->assertJsonPath('data.status', 'confirmation_sent')->assertJsonPath('data.token', null);

        expect($user->refresh()->email)->toBe($old)->and($user->pending_email)->toBe('next@example.com');
    });

    it('refuses a wrong password and an address already in use', function () {
        config(['hr.mail.enabled' => false]);
        $user = emailOwner();
        $old = $user->email;
        $other = emailOwner();
        actingAsUser($user);

        $this->postJson('/api/v1/auth/change-email', ['email' => 'x@example.com', 'current_password' => 'wrong-password'])
            ->assertUnprocessable()->assertJsonValidationErrors(['current_password']);
        $this->postJson('/api/v1/auth/change-email', ['email' => strtoupper((string) $other->email), 'current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->postJson('/api/v1/auth/change-email', ['email' => 'not-an-email', 'current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email']);

        expect($user->refresh()->email)->toBe($old);
    });

    it('needs a signed-in user', function () {
        $this->postJson('/api/v1/auth/change-email', [])->assertUnauthorized();
    });
});
