<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend-QA item BE-03; decision V28; security review, 2026-11-24). Specs first.
 * V28: errors follow the request language. With Accept-Language: ar:
 *  (1) the DEFAULT 403 message (a policy or form-request denial with no custom message) is Arabic;
 *  (2) every validation message is Arabic, attribute names included: no English word and no raw key
 *      (validation.required, validation.attributes.x);
 *  (3) every rule message in lang/en/validation.php has an Arabic counterpart in lang/ar/validation.php;
 *  (4) every field a form request validates has an Arabic display name (the request's attributes() or
 *      validation.attributes), so ":attribute" never renders as "manager employee id" inside an Arabic sentence.
 * With no header (or en) the same answers are English and carry no Arabic text.
 * "English word" = two or more Latin letters in a row, after removing the accepted technical acronyms
 * (UUID, ULID, JSON, URL, IP, IPv4, IPv6, MAC, Base64). Digits, dates and punctuation are fine.
 * ACCEPTED 2026-11-24 (security review): untagged. Bypass probes at the end (custom denials untouched, 403 body shape,
 * a sweep of every simple API write route) hold as guards. File extensions, MIME words and CIDR in upload / IP rules
 * are accepted technical terms (e.g. "pdf, jpg, png").
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php.
 */

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = CoreWorld::build();
    config(['app.debug' => false]);
});

function be03Call(?User $u, string $method, string $uri, array $body = [], ?string $lang = 'ar'): TestResponse
{
    app('auth')->forgetGuards();
    if ($u !== null) {
        Sanctum::actingAs($u->fresh());
    }

    return test()->json($method, $uri, $body, $lang === null ? [] : ['Accept-Language' => $lang]);
}

/** Why $text is not a clean Arabic message, or null. */
function be03NotArabic(string $text): ?string
{
    if (preg_match('/\b(validation|auth|http)\.[a-z_.*]+/', $text, $m)) {
        return "raw key {$m[0]}";
    }
    if (! preg_match('/\p{Arabic}/u', $text)) {
        return 'no Arabic text';
    }
    $stripped = preg_replace('/\b(UUID|ULID|JSON|URL|IPv4|IPv6|IP|MAC|Base64)\b/', '', $text) ?? $text;
    if (preg_match('/[A-Za-z]{2,}/', $stripped, $m)) {
        return "English word '{$m[0]}'";
    }

    return null;
}

/** @return list<string> every message in an error body (top-level message and every errors.* entry) */
function be03Messages(TestResponse $r): array
{
    $out = [(string) $r->json('message')];
    foreach ((array) $r->json('errors') as $messages) {
        foreach ((array) $messages as $m) {
            $out[] = (string) $m;
        }
    }

    return $out;
}

/** @return array<string, array{string, string, array<string, mixed>}> representative invalid bodies (as HR) */
function be03InvalidBodies(CoreWorld|stdClass $w): array
{
    return [
        // required, string, max, not_regex, enum, date_format, before, email, uuid, array keys
        'employee: wrong types' => ['POST', '/api/v1/employees', [
            'employee_number' => 'a@b', 'full_name_ar' => str_repeat('x', 300), 'gender' => 'nope',
            'date_of_birth' => '2999-01-01', 'email' => 'not-an-email', 'department_id' => 'not-a-uuid',
            'job_title_id' => 'not-a-uuid', 'hire_date' => '24/11/2026', 'employment_type' => 'nope',
            'contract' => ['bogus' => 1],
        ]],
        // required (every required field missing)
        'employee: empty' => ['POST', '/api/v1/employees', []],
        // exists, unique
        'department: taken code, unknown parent and manager' => ['POST', '/api/v1/departments', [
            'code' => $w->ops->code, 'name_ar' => '', 'parent_id' => '00000000-0000-7000-8000-000000000000',
            'manager_employee_id' => '00000000-0000-7000-8000-000000000000',
        ]],
        // integer / min / max on a list filter
        'list: bad pagination' => ['GET', '/api/v1/employees?per_page=0&page=abc', []],
    ];
}

describe('BE-03 (1): the default 403 message follows the language', function () {
    it('is Arabic with ar and English without a header, for a policy denial and a form-request denial', function () {
        $cases = [
            // A.18 (2026-11-25): another employee's record now answers 404, so the policy deny is on the caller's OWN
            // record (visible) with an action they may not take.
            'policy deny (GET employees/{own}/termination-checks as an employee)' => fn (?string $l) => be03Call($this->w->employee, 'GET', "/api/v1/employees/{$this->w->employee->employee_id}/termination-checks", [], $l),
            'policy deny (GET employees as an employee)' => fn (?string $l) => be03Call($this->w->employee, 'GET', '/api/v1/employees', [], $l),
            'form-request deny (GET users as an employee)' => fn (?string $l) => be03Call($this->w->employee, 'GET', '/api/v1/users', [], $l),
        ];
        $bad = [];
        foreach ($cases as $name => $call) {
            $ar = $call('ar');
            $none = $call(null);
            if ($ar->status() !== 403 || $none->status() !== 403) {
                $bad[] = "{$name}: setup: expected 403, got ar {$ar->status()} / none {$none->status()}";

                continue;
            }
            if ($why = be03NotArabic((string) $ar->json('message'))) {
                $bad[] = "{$name} (ar): {$why}: ".$ar->json('message');
            }
            if (preg_match('/\p{Arabic}/u', (string) $none->json('message')) || trim((string) $none->json('message')) === '') {
                $bad[] = "{$name} (no header): not English: ".$none->json('message');
            }
        }
        expect($bad)->toBe([], "BE-03 (1):\n".implode("\n", $bad));
    });
});

describe('BE-03 (2): validation messages over HTTP', function () {
    it('are Arabic with ar, attribute names included, and English without a header', function () {
        $bad = [];
        foreach (be03InvalidBodies($this->w) as $name => [$method, $uri, $body]) {
            $ar = be03Call($this->w->hr, $method, $uri, $body, 'ar');
            $none = be03Call($this->w->hr, $method, $uri, $body, null);
            if ($ar->status() !== 422 || $none->status() !== 422) {
                $bad[] = "{$name}: setup: expected 422, got ar {$ar->status()} / none {$none->status()}";

                continue;
            }
            foreach (be03Messages($ar) as $m) {
                if ($why = be03NotArabic($m)) {
                    $bad[] = "{$name} (ar): {$why}: {$m}";
                }
            }
            foreach (be03Messages($none) as $m) {
                if (preg_match('/\p{Arabic}/u', $m) || preg_match('/\bvalidation\.[a-z_]+/', $m)) {
                    $bad[] = "{$name} (no header): not clean English: {$m}";
                }
            }
            if (array_keys((array) $ar->json('errors')) !== array_keys((array) $none->json('errors'))) {
                $bad[] = "{$name}: ar and en report different fields";
            }
        }
        expect(array_values(array_unique($bad)))->toBe([], "BE-03 (2):\n".implode("\n", array_unique($bad)));
    });
});

describe('BE-03 (3)/(4): translation coverage', function () {
    it('has an Arabic message for every rule message in lang/en/validation.php', function () {
        $flat = function (array $a, string $prefix = '') use (&$flat): array {
            $out = [];
            foreach ($a as $k => $v) {
                $key = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
                if (is_array($v)) {
                    $out += $flat($v, $key);
                } else {
                    $out[$key] = (string) $v;
                }
            }

            return $out;
        };
        $en = require lang_path('en/validation.php');
        $ar = require lang_path('ar/validation.php');
        unset($en['custom'], $en['attributes'], $ar['custom'], $ar['attributes']);
        $enFlat = $flat($en);
        $arFlat = $flat($ar);
        $bad = [];
        foreach ($enFlat as $key => $text) {
            if (! array_key_exists($key, $arFlat)) {
                $bad[] = "{$key}: missing in ar";

                continue;
            }
            $plain = preg_replace('/:[a-z_]+/', '', $arFlat[$key]) ?? '';
            if ($why = be03NotArabic($plain)) {
                $bad[] = "{$key}: {$why}: {$arFlat[$key]}";
            }
        }
        expect(count($enFlat))->toBeGreaterThan(100, 'setup: lang/en/validation.php looks empty')
            ->and($bad)->toBe([], 'BE-03 (3): '.count($bad)." rule messages are not Arabic:\n".implode("\n", array_slice($bad, 0, 60)));
    });

    it('has an Arabic display name for every field a form request validates', function () {
        app()->setLocale('ar');
        $global = (array) trans('validation.attributes');
        $missing = [];
        $checked = 0;
        foreach (glob(base_path('src/Modules/*/Http/Requests/*.php')) ?: [] as $file) {
            $class = 'Modules\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(base_path('src/Modules/'))));
            if (! class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $request = $class::create('/', 'POST');
            $request->setContainer(app());
            try {
                $rules = app()->call([$request, 'rules']);
            } catch (Throwable $e) {
                fwrite(STDERR, "BE-03 (4): skipped {$class}: ".mb_substr($e->getMessage(), 0, 100)."\n");

                continue;
            }
            $checked++;
            $own = $request->attributes();
            foreach (array_keys($rules) as $field) {
                $name = $own[$field] ?? ($global[$field] ?? null);
                if (! is_string($name) || be03NotArabic($name) !== null) {
                    $missing[$field][] = class_basename($class);
                }
            }
        }
        $lines = array_map(fn (string $f): string => "{$f} (".implode(', ', array_unique($missing[$f])).')', array_keys($missing));
        expect($checked)->toBeGreaterThan(150, 'setup: too few form requests could be read')
            ->and($lines)->toBe([], 'BE-03 (4): '.count($lines)." validated fields have no Arabic display name:\n".implode("\n", array_slice($lines, 0, 80)));
    });
});

describe('BE-03 re-verification: bypass probes (2026-11-24)', function () {
    it('keeps custom denial messages: they are never replaced by the generic forbidden text', function () {
        $cases = [
            'HR appointing themselves manager (organization.self_manager)' => [$this->w->hr, 'PATCH', "/api/v1/departments/{$this->w->ops->id}", ['manager_employee_id' => $this->w->hr->employee_id], 'organization.self_manager'],
            'export closed to the viewer (exports.forbidden)' => [$this->w->employee, 'POST', '/api/v1/exports', ['list' => 'employees', 'format' => 'xlsx'], 'exports.forbidden'],
        ];
        foreach ($cases as $name => [$u, $method, $uri, $body, $key]) {
            foreach (['ar', 'en'] as $lang) {
                $r = be03Call($u, $method, $uri, $body, $lang);
                expect($r->status())->toBe(403, "{$name} ({$lang}): setup: answered ".$r->status())
                    ->and($r->json('message'))->toBe(trans($key, [], $lang), "{$name} ({$lang}): the custom denial was replaced or not translated")
                    ->and($r->json('message'))->not->toBe(trans('http.forbidden', [], $lang));
            }
        }
    });

    it('answers a default 403 with only a message, in both languages, never more than before', function () {
        foreach (['ar', 'en', null] as $lang) {
            $r = be03Call($this->w->employee, 'GET', '/api/v1/users', [], $lang);
            expect($r->status())->toBe(403)
                ->and(array_keys((array) $r->json()))->toBe(['message'], 'BE-03: the 403 body carries more than a message ('.($lang ?? 'no header').')')
                ->and($r->json('message'))->toBe(trans('http.forbidden', [], $lang ?? 'en'));
        }
    });

    it('sweep: every 422 or 403 message of the simple API write routes is Arabic with ar', function () {
        $params = ['employee' => $this->w->employee->employee_id, 'department' => $this->w->ops->id, 'user' => $this->w->employee->id];
        $bad = [];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $method = collect($route->methods())->first(fn ($m) => in_array($m, ['POST', 'PUT', 'PATCH'], true));
            if (! str_starts_with($uri, 'api/v1/') || $method === null || ! str_contains($route->getActionName(), '@')) {
                continue;
            }
            preg_match_all('/\{(\w+)\??\}/', $uri, $m);
            if (array_diff($m[1], array_keys($params)) !== []) {
                continue;
            }
            foreach ($m[1] as $p) {
                $uri = str_replace(['{'.$p.'}', '{'.$p.'?}'], $params[$p], $uri);
            }
            [$class, $fn] = explode('@', $route->getActionName());
            $keys = [];
            foreach ((new ReflectionMethod($class, $fn))->getParameters() as $param) {
                $type = $param->getType() instanceof ReflectionNamedType ? $param->getType()->getName() : null;
                if ($type !== null && is_subclass_of($type, FormRequest::class)) {
                    $request = $type::create('/', 'POST');
                    $request->setContainer(app());
                    try {
                        $keys = array_unique(array_map(fn ($k) => explode('.', (string) $k)[0], array_keys(app()->call([$request, 'rules']))));
                    } catch (Throwable) {
                    }
                }
            }
            if ($keys === []) {
                continue;
            }
            foreach ([[], array_fill_keys($keys, 'zz')] as $body) {
                foreach ([$this->w->hr, $this->w->sysadmin, $this->w->employee] as $u) {
                    $r = be03Call($u, $method, '/'.$uri, $body, 'ar');
                    if (! in_array($r->status(), [403, 422], true)) {
                        continue;
                    }
                    $checked++;
                    foreach (be03Messages($r) as $msg) {
                        $plain = preg_replace('/\b(pdf|jpe?g|png|xlsx|CIDR)\b/i', '', $msg) ?? $msg;
                        if ($why = be03NotArabic($plain)) {
                            $bad["{$msg}"] = "{$method} {$route->uri()}: {$why}: {$msg}";
                        }
                    }
                }
            }
        }
        expect($checked)->toBeGreaterThan(300, 'setup: the sweep reached too few 403/422 answers')
            ->and(array_values($bad))->toBe([], "BE-03 sweep:\n".implode("\n", array_slice(array_values($bad), 0, 40)));
    });
});
