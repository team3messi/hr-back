<?php

declare(strict_types=1);

use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

it('revokes only the current token on logout', function () {
    $user = User::factory()->create();
    $current = $user->createToken('a')->plainTextToken;
    $user->createToken('b');

    $this->withToken($current)->postJson('/api/v1/auth/logout')->assertOk();

    expect($user->tokens()->pluck('name')->all())->toBe(['b'])
        ->and(AuditLog::query()->where('action', AuditAction::Logout)->sole()->meta)->toBe(['all_devices' => false]);
});

it('revokes every token on logout-all', function () {
    $user = User::factory()->create();
    $current = $user->createToken('a')->plainTextToken;
    $user->createToken('b');

    $this->withToken($current)->postJson('/api/v1/auth/logout-all')->assertOk();

    expect($user->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', AuditAction::Logout)->sole()->meta)->toBe(['all_devices' => true]);
});

it('works while the temporary password is still unchanged', function () {
    $user = User::factory()->mustChangePassword()->create();
    $token = $user->createToken('a')->plainTextToken;

    $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
});

it('requires authentication', function (string $uri) {
    $this->postJson($uri)->assertUnauthorized();
})->with(['/api/v1/auth/logout', '/api/v1/auth/logout-all']);
