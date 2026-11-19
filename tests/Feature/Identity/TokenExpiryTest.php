<?php

declare(strict_types=1);

use Modules\Identity\Models\User;

it('accepts a token used within the last 30 days and refreshes its last use', function () {
    $user = User::factory()->create();
    $token = $user->createToken('a');

    $this->travel(29)->days();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();

    $this->travel(29)->days();
    $this->withToken($token->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();
});

it('rejects a token never used for more than 30 days since its creation', function () {
    $token = User::factory()->create()->createToken('a');

    $this->travel(31)->days();

    $this->withToken($token->plainTextToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('rejects a token whose last use is more than 30 days ago', function () {
    $token = User::factory()->create()->createToken('a');
    $token->accessToken->forceFill(['last_used_at' => now()->subDays(31)])->save();

    $this->withToken($token->plainTextToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('rejects tokens of disabled accounts', function () {
    $user = User::factory()->create();
    $token = $user->createToken('a')->plainTextToken;
    $user->update(['is_active' => false]);

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
});
