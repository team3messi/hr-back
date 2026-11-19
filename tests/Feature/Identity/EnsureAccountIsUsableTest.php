<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'account.usable'])->get('/api/v1/__usable-probe', fn () => ['ok' => true]);
});

it('lets an active account with a changed password through', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/v1/__usable-probe')->assertOk();
});

it('requires authentication', function () {
    $this->getJson('/api/v1/__usable-probe')->assertUnauthorized();
});

it('blocks accounts that must still change their temporary password', function () {
    Sanctum::actingAs(User::factory()->mustChangePassword()->create());

    $this->getJson('/api/v1/__usable-probe')
        ->assertForbidden()
        ->assertJsonPath('code', 'password_change_required');
});

it('blocks an already-authenticated user whose account was disabled and revokes their access and refresh tokens', function () {
    $user = User::factory()->inactive()->create();
    $user->createToken('test');
    app(AuthTokens::class)->issue($user, null, null, null);
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/__usable-probe')
        ->assertForbidden()
        ->assertJsonPath('code', 'account_disabled');

    expect($user->tokens()->count())->toBe(0)
        ->and($user->refreshTokens()->whereNull('revoked_at')->count())->toBe(0);
});

it('rejects the token of a disabled account at authentication (401)', function () {
    $user = User::factory()->inactive()->create();
    $token = $user->createToken('test')->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/__usable-probe')->assertUnauthorized();
});
