<?php

declare(strict_types=1);

use Illuminate\Contracts\Translation\HasLocalePreference;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

it('defaults to Arabic and exposes the locale preference to mail and notifications', function () {
    $user = User::factory()->create();

    expect($user->fresh())->toBeInstanceOf(HasLocalePreference::class)
        ->and($user->fresh()?->preferredLocale())->toBe('ar');
});

it('saves the language from Accept-Language at login', function (string $header, string $expected) {
    User::factory()->create(['email' => 'ali@company.test', 'locale' => 'ar']);

    $this->withHeader('Accept-Language', $header)
        ->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])
        ->assertOk()
        ->assertJsonPath('data.user.locale', $expected);

    expect(User::query()->sole()->locale)->toBe($expected);
})->with([
    'english' => ['en', 'en'],
    'english with region and weights' => ['en-US,en;q=0.9', 'en'],
    'arabic' => ['ar', 'ar'],
]);

it('keeps the saved language when the login request names no supported language', function (?string $header) {
    User::factory()->create(['email' => 'ali@company.test', 'locale' => 'en']);

    $request = $header === null ? $this : $this->withHeader('Accept-Language', $header);
    $request->postJson('/api/v1/auth/login', ['login' => 'ali@company.test', 'password' => 'password1'])->assertOk();

    expect(User::query()->sole()->locale)->toBe('en');
})->with(['no header' => [null], 'unsupported language' => ['fr-FR']]);

it('shows the locale on auth/me', function () {
    Sanctum::actingAs(User::factory()->create(['locale' => 'en']));

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.locale', 'en');
});

it('lets a user change their language, even before changing the temporary password', function () {
    $user = User::factory()->mustChangePassword()->create();
    Sanctum::actingAs($user);

    $this->patchJson('/api/v1/auth/me/locale', ['locale' => 'en'])
        ->assertOk()
        ->assertJsonPath('data.locale', 'en');

    expect($user->fresh()?->preferredLocale())->toBe('en');
});

it('validates the language', function (mixed $locale) {
    Sanctum::actingAs(User::factory()->create());

    $this->patchJson('/api/v1/auth/me/locale', ['locale' => $locale])->assertUnprocessable()->assertJsonValidationErrors('locale');
})->with(['missing' => [null], 'unsupported' => ['fr']]);

it('requires authentication', function () {
    $this->patchJson('/api/v1/auth/me/locale', ['locale' => 'en'])->assertUnauthorized();
});
