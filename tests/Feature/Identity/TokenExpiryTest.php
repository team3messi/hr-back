<?php

declare(strict_types=1);

use Modules\Identity\Models\User;

/*
| Access tokens are short-lived (hr.auth.access_token_minutes = 15). The 30-day inactivity rule (Q12)
| now applies to the refresh cookie: see RefreshTokenTest.
*/

beforeEach(fn () => $this->freezeSecond());

it('gives login access tokens an expiry of 15 minutes', function () {
    User::factory()->create(['email' => 'ali@company.test']);

    $token = $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertOk()->json('data.token');

    $this->travel(15)->minutes();
    $this->travel(-1)->seconds(); // 14:59
    $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

    app('auth')->forgetGuards();
    $this->travel(1)->seconds(); // 15:00
    $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('honours the configured access token lifetime', function () {
    config(['hr.auth.access_token_minutes' => 5]);
    User::factory()->create(['email' => 'ali@company.test']);

    $this->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertOk()->assertJsonPath('data.expires_in', 300);

    expect(User::query()->sole()->tokens()->sole()->expires_at?->equalTo(now()->addMinutes(5)))->toBeTrue();
});

it('rejects tokens of disabled accounts', function () {
    $user = User::factory()->create();
    $token = $user->createToken('a')->plainTextToken;
    $user->update(['is_active' => false]);

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
});
