<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

function changePasswordPayload(array $overrides = []): array
{
    return [
        'current_password' => 'password1',
        'password' => 'newPass99',
        'password_confirmation' => 'newPass99',
        ...$overrides,
    ];
}

it('changes the password, clears the flag and replaces every token with a new session for this device', function () {
    $user = User::factory()->mustChangePassword()->create();
    $current = $user->createToken('current');
    $user->createToken('other');

    $newToken = $this->withToken($current->plainTextToken)
        ->postJson('/api/v1/auth/change-password', changePasswordPayload())
        ->assertOk()
        ->json('data.token');

    $user->refresh();
    expect(Hash::check('newPass99', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeFalse()
        ->and($user->tokens()->count())->toBe(1)
        ->and($user->tokens()->whereKey($current->accessToken->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', AuditAction::PasswordChanged)->sole()->subject_id)->toBe($user->id);

    // This device continues with the new token, and the account is now usable.
    app('auth')->forgetGuards();
    $this->withToken($newToken)->getJson('/api/v1/auth/me')->assertJsonPath('data.must_change_password', false);
});

it('never writes the password to the audit log', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/auth/change-password', changePasswordPayload())->assertOk();

    expect(json_encode(AuditLog::all()->toArray()))->not->toContain('newPass99');
});

it('rejects a wrong current password', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/auth/change-password', changePasswordPayload(['current_password' => 'nope1234']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');
});

it('enforces the password rules, confirmation and a different password', function (array $overrides) {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/auth/change-password', changePasswordPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');
})->with([
    'too short' => [['password' => 'ab1', 'password_confirmation' => 'ab1']],
    'no number' => [['password' => 'onlyletters', 'password_confirmation' => 'onlyletters']],
    'no letter' => [['password' => '12345678', 'password_confirmation' => '12345678']],
    'not confirmed' => [['password_confirmation' => 'other999x']],
    'same as current' => [['password' => 'password1', 'password_confirmation' => 'password1']],
    'missing' => [['password' => null]],
]);

it('requires authentication', function () {
    $this->postJson('/api/v1/auth/change-password', changePasswordPayload())->assertUnauthorized();
});
