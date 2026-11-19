<?php

declare(strict_types=1);
use Illuminate\Support\Arr;

it('returns Arabic validation messages with Arabic field names for Arabic requests', function () {
    $this->withHeader('Accept-Language', 'ar')
        ->postJson('/api/v1/auth/login', [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.login.0', 'حقل اسم الدخول مطلوب.')
        ->assertJsonPath('errors.password.0', 'حقل كلمة المرور مطلوب.');
});

it('returns English validation messages for English requests', function () {
    $this->withHeader('Accept-Language', 'en')
        ->postJson('/api/v1/auth/login', [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.login.0', 'The login field is required.');
});

it('translates the password rule messages', function () {
    $this->withHeader('Accept-Language', 'ar')
        ->postJson('/api/v1/auth/reset-password', ['token' => 't', 'email' => 'a@x.test', 'password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.password.0', 'يجب أن يحتوي حقل كلمة المرور على رقم واحد على الأقل.');
});

it('has an Arabic message for every key of the framework English file', function () {
    $english = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
    $arabic = require lang_path('ar/validation.php');

    $keys = fn (array $lines): array => array_keys(Arr::dot(Arr::except($lines, ['custom', 'attributes'])));

    expect($keys($arabic))->toEqualCanonicalizing($keys($english));
});
