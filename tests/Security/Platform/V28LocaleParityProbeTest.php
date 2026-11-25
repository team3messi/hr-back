<?php

declare(strict_types=1);

/*
 * SECURITY PROBES (decision V28, light review, security review, 2026-11-24). English is now the API default:
 * an error must not say more in one language than in the other. 401 / 403 / 404 / 405 / 422 / unknown route answer the
 * same JSON keys in en and ar, and no message names a model class, a table, an id or a stack frame. An unsupported or
 * hostile Accept-Language falls back to English (never loads another locale).
 * L-V28a (accepted 2026-11-24, untagged): a 404 from route-model binding says "No query results for model [Modules\\…\\Employee] <id>" (debug
 * off, both languages; not caused by V28): it names the model class and the id, and is never translated.
 * Not pinned: 403 (no access at all) vs 404 (unknown id) on a permission-gated record route is the accepted precedent
 * (the clearance precedent: "403 for anyone with no access"); ids are random UUIDv7.
 */

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = CoreWorld::build();
    config(['app.debug' => false]); // as in production: the probe checks what a production error says
});

function v28Call(string $method, string $uri, string $lang, array $body = []): TestResponse
{
    return test()->json($method, $uri, $body, ['Accept-Language' => $lang]);
}

it('L-V28a: errors answer the same keys in en and ar and never name a model, table or id', function () {
    $hidden = (string) Str::uuid7();
    $cases = [
        'unauthenticated' => fn (string $l) => v28Call('GET', '/api/v1/auth/me', $l),
        'missing complaint' => function (string $l) use ($hidden) {
            Sanctum::actingAs($this->w->employee);

            return v28Call('GET', "/api/v1/complaints/{$hidden}", $l);
        },
        'missing employee' => function (string $l) use ($hidden) {
            Sanctum::actingAs($this->w->hr);

            return v28Call('GET', "/api/v1/employees/{$hidden}", $l);
        },
        'forbidden' => function (string $l) {
            Sanctum::actingAs($this->w->employee);

            return v28Call('GET', '/api/v1/users', $l);
        },
        'validation' => function (string $l) {
            Sanctum::actingAs($this->w->employee);

            return v28Call('POST', '/api/v1/complaints', $l, ['level' => 'nope']);
        },
        'unknown route' => fn (string $l) => v28Call('GET', '/api/v1/no-such-route-'.Str::random(6), $l),
        'wrong method' => fn (string $l) => v28Call('DELETE', '/api/v1/complaints/accused-options', $l),
    ];
    $fail = [];
    foreach ($cases as $name => $call) {
        app('auth')->forgetGuards();
        $en = $call('en');
        app('auth')->forgetGuards();
        $ar = $call('ar');
        if ($en->status() !== $ar->status()) {
            $fail[] = "{$name}: status en {$en->status()} vs ar {$ar->status()}";
        }
        $keys = fn ($r): array => collect(Arr::dot((array) $r->json()))->keys()->sort()->values()->all();
        if ($keys($en) !== $keys($ar)) {
            $fail[] = "{$name}: keys differ en ".json_encode($keys($en)).' vs ar '.json_encode($keys($ar));
        }
        foreach (['en' => $en, 'ar' => $ar] as $l => $r) {
            $body = (string) $r->getContent();
            if (preg_match('/Modules\\\\\\\\|App\\\\\\\\|No query results|SQLSTATE|\.php|"trace"|"file"|'.preg_quote($hidden, '/').'/', $body)) {
                $fail[] = "{$name} ({$l}): the body leaks internals: ".mb_substr($body, 0, 200);
            }
        }
    }
    expect($fail)->toBe([], implode("\n", $fail));
});

it('an unsupported or hostile Accept-Language answers in English', function (string $header) {
    $r = test()->getJson('/api/v1/auth/me', ['Accept-Language' => $header]);
    expect($r->status())->toBe(401)
        ->and((bool) preg_match('/\p{Arabic}/u', (string) $r->json('message')))->toBeFalse("header {$header}: not English");
})->with(['fr', '../../storage/x', 'ar/../en', '*', 'xx-ar']);

it('L-V28a: a 404 for a missing record is a generic, localized message (no model class, no id)', function (string $lang) {
    Sanctum::actingAs($this->w->hr);
    $id = (string) Str::uuid7();
    $r = v28Call('GET', "/api/v1/employees/{$id}", $lang);
    $message = (string) $r->json('message');
    expect($r->status())->toBe(404)
        ->and(str_contains($message, 'Modules\\') || str_contains($message, $id) || str_contains($message, 'No query results'))->toBeFalse("L-V28a ({$lang}): {$message}")
        ->and($message !== '')->toBeTrue("L-V28a ({$lang}): empty message")
        ->and((bool) preg_match('/\p{Arabic}/u', $message))->toBe($lang === 'ar', "L-V28a ({$lang}): not in the request language: {$message}");
})->with(['en', 'ar']);

it('L-V28a bypass: every way a missing record surfaces answers the same generic, localized 404', function (string $lang) {
    // A lookup inside an action (findOrFail / firstOrFail), not route binding; a non-JSON Accept on an api path;
    // a scoped child binding; a soft-deleted record.
    Route::middleware('api')->get('api/v1/_v28probe/find/{id}', fn (string $id) => Employee::query()->findOrFail($id));
    Route::middleware('api')->get('api/v1/_v28probe/first/{id}', fn (string $id) => Employee::query()->where('id', $id)->firstOrFail());
    Route::middleware(['api', SubstituteBindings::class])->get('api/v1/_v28probe/bound/{employee}', fn (Employee $employee) => $employee->id);
    $id = (string) Str::uuid7();
    $deleted = Employee::factory()->create();
    $deleted->delete();
    Sanctum::actingAs($this->w->hr);
    $expected = trans('http.not_found', [], $lang);
    $cases = [
        'findOrFail' => test()->json('GET', "/api/v1/_v28probe/find/{$id}", [], ['Accept-Language' => $lang]),
        'firstOrFail' => test()->json('GET', "/api/v1/_v28probe/first/{$id}", [], ['Accept-Language' => $lang]),
        'binding' => test()->json('GET', "/api/v1/_v28probe/bound/{$id}", [], ['Accept-Language' => $lang]),
        'soft-deleted' => test()->json('GET', "/api/v1/_v28probe/bound/{$deleted->id}", [], ['Accept-Language' => $lang]),
        'html accept' => test()->get("/api/v1/employees/{$id}", ['Accept' => 'text/html', 'Accept-Language' => $lang]),
    ];
    $fail = [];
    foreach ($cases as $label => $r) {
        $body = (string) $r->getContent();
        if ($r->status() !== 404 || $r->json('message') !== $expected) {
            $fail[] = "{$label}: {$r->status()} ".mb_substr($body, 0, 160);
        }
        if (str_contains($body, 'Modules\\') || str_contains($body, 'Employee') || str_contains($body, $id) || str_contains($body, (string) $deleted->id)) {
            $fail[] = "{$label}: names the model or the id";
        }
    }
    expect($fail)->toBe([], "L-V28a ({$lang}):\n".implode("\n", $fail));
})->with(['en', 'ar']);

it('L-V28a guard: a malformed id never leaks SQL or a class (404 or 422, generic)', function () {
    Sanctum::actingAs($this->w->hr);
    $r = v28Call('GET', "/api/v1/employees/not-a-uuid'--", 'en');
    $body = (string) $r->getContent();
    expect(in_array($r->status(), [404, 422], true))->toBeTrue("malformed id: {$r->status()}")
        ->and((bool) preg_match('/SQLSTATE|Modules\\\\|select |invalid input syntax/i', $body))->toBeFalse("malformed id leaks: {$body}");
});
