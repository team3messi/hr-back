<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner item OBS-1, auditor 2, 2026-11-23). Target: tests/Security/Platform/.
 * Rule: every /api/* request answers JSON whatever the Accept header. Today an unauthenticated request without
 * `Accept: application/json` is a 500 (the guest redirect calls route('login'), which doesn't exist).
 * Pinned here:
 *  (1) EVERY API route behind auth:sanctum (taken from the router, so a new route is covered automatically),
 *      unauthenticated, with no Accept header, `Accept: text/html` and `Accept: *\/*` → 401, a JSON body with `message`;
 *      never a 5xx, a redirect or HTML;
 *  (2) authenticated, no Accept header: a forbidden call → 403 JSON; an unknown id → 404 JSON; a validation error →
 *      422 JSON {message, errors} (never the web redirect back);
 *  (3) an unknown /api/v1 path → 404 JSON.
 * Route parameters are filled to satisfy each route's own constraint (numeric → 1, otherwise a fresh uuid), so the
 * request reaches the auth layer instead of a route-mismatch 404.
 * Tagged: (1) fails today (500 without an Accept header, on all 309 routes × 3 variants). (2) and (3) already hold
 * (untagged guards), so the central fix cannot regress them.
 */

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/** @return array<string, string> the server vars for an Accept variant (null = no Accept header at all) */
function obsServer(?string $accept): array
{
    return $accept === null ? [] : ['HTTP_ACCEPT' => $accept];
}

/** @return list<string> why $r is not a JSON answer with $status (empty = fine) */
function obsJsonProblems(TestResponse $r, int $status, string $where, bool $errors = false): array
{
    $p = [];
    if ($r->status() !== $status) {
        $p[] = "{$where}: {$r->status()} (expected {$status})";
    }
    if (! str_contains((string) $r->headers->get('Content-Type'), 'json')) {
        $p[] = "{$where}: Content-Type ".json_encode($r->headers->get('Content-Type')).' (expected JSON)';
    }
    $body = json_decode((string) $r->getContent(), true);
    if (! is_array($body) || ! is_string($body['message'] ?? null)) {
        $p[] = "{$where}: the body is not JSON with a message: ".mb_substr((string) $r->getContent(), 0, 80);
    } elseif ($errors && ! is_array($body['errors'] ?? null)) {
        $p[] = "{$where}: a 422 without `errors`";
    }

    return $p;
}

function obsUri(Route $route): string
{
    $uri = $route->uri();
    foreach ($route->parameterNames() as $name) {
        $pattern = $route->wheres[$name] ?? null;
        $value = is_string($pattern) && preg_match('/^\[0-9\]\+$|^\\\\d\+$/', $pattern) === 1 ? '1' : (string) Str::uuid7();
        $uri = preg_replace('/\{'.preg_quote($name, '/').'\??\}/', $value, $uri) ?? $uri;
    }

    return '/'.ltrim($uri, '/');
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
});

it('OBS-1 (1): every auth:sanctum API route, unauthenticated, answers 401 JSON with no Accept header, text/html or */*', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $r): bool => str_starts_with($r->uri(), 'api/') && in_array('auth:sanctum', $r->gatherMiddleware(), true));
    expect($routes->count())->toBeGreaterThan(200, 'setup: the route list looks incomplete');
    $problems = [];
    foreach ($routes as $route) {
        $method = collect($route->methods())->first(fn (string $m): bool => $m !== 'HEAD') ?? 'GET';
        $uri = obsUri($route);
        foreach ([null, 'text/html', '*/*'] as $accept) {
            app('auth')->forgetGuards();
            $r = $this->call($method, $uri, [], [], [], obsServer($accept));
            array_push($problems, ...obsJsonProblems($r, 401, "{$method} {$uri} [Accept: ".($accept ?? 'none').']'));
        }
    }
    $count = count($problems);
    expect($problems)->toBe([], "OBS-1: {$count} non-JSON / non-401 answers:\n".implode("\n", array_slice($problems, 0, 40)));
});

it('OBS-1 (2): authenticated without an Accept header, a forbidden call is 403 JSON, an unknown id 404 JSON, a validation error 422 JSON {message, errors}', function () {
    $w = CoreWorld::build();
    $problems = [];
    Sanctum::actingAs($w->employee->fresh());
    array_push($problems, ...obsJsonProblems($this->call('GET', '/api/v1/users'), 403, 'GET users as a plain employee'));
    array_push($problems, ...obsJsonProblems($this->call('GET', '/api/v1/employees/'.Str::uuid7()), 404, 'GET employees/{unknown}'));
    array_push($problems, ...obsJsonProblems($this->call('POST', '/api/v1/leave-requests', []), 422, 'POST leave-requests {}', true));
    Sanctum::actingAs($w->hr->fresh());
    array_push($problems, ...obsJsonProblems($this->call('POST', '/api/v1/employees', ['employee_number' => '']), 422, 'POST employees (invalid) as HR', true));
    expect($problems)->toBe([], "OBS-1:\n".implode("\n", $problems));
});

it('OBS-1 (3): an unknown /api/v1 path answers 404 JSON, with or without authentication and Accept', function () {
    $w = CoreWorld::build();
    $problems = [];
    foreach ([null, 'text/html', '*/*'] as $accept) {
        app('auth')->forgetGuards();
        array_push($problems, ...obsJsonProblems($this->call('GET', '/api/v1/no-such-endpoint-obs1', [], [], [], obsServer($accept)), 404, 'guest [Accept: '.($accept ?? 'none').']'));
    }
    Sanctum::actingAs($w->employee->fresh());
    array_push($problems, ...obsJsonProblems($this->call('GET', '/api/v1/no-such-endpoint-obs1'), 404, 'signed in, no Accept'));
    expect($problems)->toBe([], "OBS-1:\n".implode("\n", $problems));
});

it('OBS-1 bypass guards: a wrong method (405), a throttled call (429) and an application/xml Accept still answer JSON', function () {
    $w = CoreWorld::build();
    $problems = [];
    app('auth')->forgetGuards();
    array_push($problems, ...obsJsonProblems($this->call('DELETE', '/api/v1/auth/login', [], [], [], obsServer('application/xml')), 405, 'DELETE auth/login [Accept: application/xml]'));
    app('auth')->forgetGuards();
    array_push($problems, ...obsJsonProblems($this->call('GET', '/api/v1/auth/me', [], [], [], obsServer('application/xml')), 401, 'guest auth/me [Accept: application/xml]'));
    Sanctum::actingAs($w->hr->fresh());
    $last = null;
    for ($i = 0; $i < 70; $i++) {
        $last = $this->call('GET', '/api/v1/employees/options?search=x'.$i);
        if ($last->status() === 429) {
            break;
        }
    }
    array_push($problems, ...obsJsonProblems($last, 429, 'throttled employees/options, no Accept'));
    expect($problems)->toBe([], "OBS-1:\n".implode("\n", $problems));
});
