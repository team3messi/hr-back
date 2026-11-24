<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\Organization\Models\JobTitle;
use Modules\Shared\Http\Middleware\SetLocaleFromHeader;

beforeEach(function () {
    Route::middleware('api')->get('/api/v1/__locale-probe', fn () => ['locale' => app()->getLocale()]);
});

it('defaults API responses to English when no language is requested (V28)', function () {
    // Laravel test requests send "Accept-Language: en-us" by default; clear it to test the real default.
    $this->getJson('/api/v1/__locale-probe', ['Accept-Language' => ''])->assertJson(['locale' => 'en']);
});

it('switches to Arabic with the Accept-Language header', function () {
    $this->getJson('/api/v1/__locale-probe', ['Accept-Language' => 'ar'])->assertJson(['locale' => 'ar']);
});

it('switches to English with the Accept-Language header', function () {
    $this->getJson('/api/v1/__locale-probe', ['Accept-Language' => 'en'])->assertJson(['locale' => 'en']);
});

it('resets to English on a request without the header after an Arabic request', function () {
    $this->getJson('/api/v1/__locale-probe', ['Accept-Language' => 'ar'])->assertJson(['locale' => 'ar']);

    $this->getJson('/api/v1/__locale-probe', ['Accept-Language' => ''])->assertJson(['locale' => 'en']);
});

it('ignores unsupported languages and falls back to English', function () {
    $this->getJson('/api/v1/__locale-probe', ['Accept-Language' => 'fr'])->assertJson(['locale' => 'en']);
});

it('returns the translated name for the current locale, falling back to Arabic', function () {
    $withEnglish = JobTitle::factory()->create(['name_ar' => 'مهندس', 'name_en' => 'Engineer']);
    $arabicOnly = JobTitle::factory()->create(['name_ar' => 'سائق', 'name_en' => null]);

    app()->setLocale('ar');
    expect($withEnglish->name)->toBe('مهندس');

    app()->setLocale('en');
    expect($withEnglish->name)->toBe('Engineer')
        ->and($arabicOnly->name)->toBe('سائق');
});

it('falls back to the default language when the header is completely absent (no carry-over)', function () {
    app()->setLocale('ar'); // left over from a previous request in the same process

    $request = Request::create('/api/v1/anything');
    $request->headers->remove('Accept-Language');

    (new SetLocaleFromHeader)->handle($request, fn () => response('ok'));

    expect(app()->getLocale())->toBe('en');
});
