<?php

declare(strict_types=1);

/*
 * RC-04 / RC-05 (pre-delivery review, 2026-11-25), beyond the reviewer's spec (tests/Security/Platform/RCProduction…):
 * the API's baseline headers (also on unmatched routes; a header the response set wins; non-API paths untouched),
 * and the known-default-password refusal (case-insensitive, also on reset, message in ar and en).
 */

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

it('adds nosniff, no-referrer and DENY to every API answer, unmatched routes included', function () {
    foreach ([$this->getJson('/api/v1/auth/me'), $this->getJson('/api/v1/no-such-route')] as $response) {
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY');
    }
});

it('keeps a header the response already set, and leaves non-API paths alone', function () {
    Route::get('api/v1/rc-probe', fn () => response('x')->header('X-Frame-Options', 'SAMEORIGIN'));

    $this->get('/api/v1/rc-probe')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($this->get('/up')->headers->has('Referrer-Policy'))->toBeFalse();
});

it('refuses a known default password whatever its case, with a message in the request language', function (string $locale, string $text) {
    $user = User::factory()->create(['password' => 'Curr3nt-Pass']);
    Sanctum::actingAs($user);

    $this->withHeader('Accept-Language', $locale)->postJson('/api/v1/auth/change-password', [
        'current_password' => 'Curr3nt-Pass', 'password' => 'PassWord123', 'password_confirmation' => 'PassWord123',
    ])->assertUnprocessable()->assertJsonValidationErrors(['password' => $text]);
})->with([
    'en' => ['en', 'too common'],
    'ar' => ['ar', 'شائعة'],
]);

it('refuses a known default password on reset too, and still accepts a strong one', function () {
    $user = User::factory()->create(['email' => 'rc05@company.test']);
    $token = Password::broker()->createToken($user);

    $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'email' => 'rc05@company.test', 'password' => 'password1', 'password_confirmation' => 'password1'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'email' => 'rc05@company.test', 'password' => 'Str0ng-pass', 'password_confirmation' => 'Str0ng-pass'])
        ->assertOk();
});
