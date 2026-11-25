<?php

declare(strict_types=1);

/*
 * V28 (owner): the API answers in English by default and in Arabic with `Accept-Language: ar`; JSON carries UTF-8
 * text (no \u escapes); emails and notifications use the RECIPIENT's saved language, never the request's; printable
 * documents (here: an export's PDF) are always Arabic.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Exports\Models\Export;
use Modules\Identity\Models\User;

require_once dirname(__DIR__, 2).'/Security/Exports/ExportsSupport.php';

it('answers in English without Accept-Language, also for validation and 401 messages', function () {
    $validation = $this->postJson('/api/v1/auth/login', [])->assertUnprocessable();
    expect($validation->json('message'))->toMatch('/[a-z]/i')->not->toMatch('/\p{Arabic}/u');

    $guest = $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    expect($guest->json('message'))->toBe('Unauthenticated.');
});

it('answers in Arabic with Accept-Language: ar, as UTF-8 text (no \\u escapes)', function () {
    $response = $this->withHeaders(['Accept-Language' => 'ar'])->postJson('/api/v1/auth/login', [])->assertUnprocessable();

    expect($response->json('message'))->toMatch('/\p{Arabic}/u')
        ->and($response->getContent())->toMatch('/\p{Arabic}/u')
        ->and($response->getContent())->not->toContain('\u06');
});

it('translates the default 401 and the throttle 429 (Accept-Language: ar → Arabic; English unchanged)', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    $arabic = $this->getJson('/api/v1/auth/me', ['Accept-Language' => 'ar'])->assertUnauthorized(); // per request: withHeaders() would stick
    expect($arabic->json('message'))->toBe(__('http.unauthenticated', [], 'ar'))->toMatch('/\p{Arabic}/u');

    foreach (range(1, 6) as $_) {
        $this->postJson('/api/v1/auth/confirm-email', ['token' => 'not-a-token'])->assertUnprocessable();
    }
    $english = $this->postJson('/api/v1/auth/confirm-email', ['token' => 'not-a-token'])->assertTooManyRequests();
    expect($english->json('message'))->toBe('Too Many Attempts.')
        ->and($english->headers->get('Retry-After'))->not->toBeNull();

    $limited = $this->postJson('/api/v1/auth/confirm-email', ['token' => 'not-a-token'], ['Accept-Language' => 'ar'])->assertTooManyRequests();
    expect($limited->json('message'))->toBe(__('http.too_many_attempts', [], 'ar'))
        ->and($limited->headers->get('Retry-After'))->not->toBeNull('the Retry-After header is kept');
});

it('falls back to English for an unsupported language, and ignores the user\'s saved language', function () {
    $user = User::factory()->create(['locale' => 'ar']);
    Sanctum::actingAs($user);

    $response = $this->withHeaders(['Accept-Language' => 'fr-FR'])->postJson('/api/v1/auth/change-password', [])->assertUnprocessable();

    expect($response->json('message'))->not->toMatch('/\p{Arabic}/u');
});

it('answers an unmatched API route as JSON in English by default (the middleware is global)', function () {
    $english = $this->getJson('/api/v1/no-such-route')->assertNotFound();

    expect((string) $english->json('message'))->not->toMatch('/\p{Arabic}/u')
        ->and($english->headers->get('Content-Type'))->toContain('application/json');
});

it('reads the first supported language of the header, by primary subtag and q order', function () {
    $ar = $this->withHeaders(['Accept-Language' => 'fr;q=0.9, ar-IQ;q=0.8, en;q=0.1'])->postJson('/api/v1/auth/login', []);
    $en = $this->withHeaders(['Accept-Language' => 'en-GB, ar;q=0.5'])->postJson('/api/v1/auth/login', []);

    expect($ar->json('message'))->toMatch('/\p{Arabic}/u')
        ->and($en->json('message'))->not->toMatch('/\p{Arabic}/u');
});

it('writes notifications in each RECIPIENT\'s saved language, never the request\'s', function () {
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $x = expWorld();
    $hrArabic = $x->w->hr;
    $hrArabic->forceFill(['locale' => 'ar'])->save();
    $hrEnglish = $x->w->admin;
    $hrEnglish->forceFill(['locale' => 'en'])->save();

    Sanctum::actingAs($x->w->employee->fresh());
    $this->withHeaders(['Accept-Language' => 'en'])->post('/api/v1/trainings', [
        'course_name' => 'V28 course', 'provider' => 'Institute', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02',
        'hours' => '8', 'certificate' => UploadedFile::fake()->createWithContent('c.pdf', "%PDF-1.4\n%%EOF\n"),
    ], ['Accept' => 'application/json'])->assertCreated();

    $title = fn (User $u): string => (string) json_decode((string) DB::table('notifications')->where('notifiable_id', $u->id)->latest('created_at')->value('data'), true)['title'];

    expect($title($hrArabic))->toBe('تدريب جديد للمراجعة')
        ->and($title($hrEnglish))->toBe('New training to verify');
});

it('builds an export\'s PDF in Arabic whatever the request language', function () {
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $x = expWorld();

    $id = expRun($x->w->hr, 'employees', [], 'pdf'); // requested without Accept-Language: the API answers in English
    $bytes = (string) Storage::disk('local')->get((string) Export::query()->findOrFail($id)->file_path);

    expect(preg_match('#/Title \((.*?)\)\s*/#s', $bytes, $m))->toBe(1);
    $title = mb_convert_encoding(substr(stripcslashes($m[1]), 2), 'UTF-8', 'UTF-16BE'); // drop the BOM
    expect($title)->toBe(__('exports.lists.employees', [], 'ar'));
});
