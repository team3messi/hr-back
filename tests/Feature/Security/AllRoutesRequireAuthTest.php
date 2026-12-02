<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/*
| Every API route is authenticated unless it is on an explicit allow-list. A new route that forgets `auth:sanctum`
| (or `account.usable`) fails here. The routes are read from the real router, so the check grows with the API.
*/

const PUBLIC_API_ROUTES = [
    // Authentication itself.
    'POST api/v1/auth/login',
    'POST api/v1/auth/refresh',          // the HttpOnly refresh cookie authenticates it
    'POST api/v1/auth/logout',           // works with the refresh cookie alone
    'POST api/v1/auth/forgot-password',
    'POST api/v1/auth/reset-password',
    'POST api/v1/auth/confirm-email',    // G-41: the one-time token from the link sent to the new address (throttled)
];

const SIGNED_API_ROUTES = [
    // Short-lived signed links returned by an authenticated "download link" endpoint.
    'GET api/v1/attachments/{attachment}/file',
    'GET api/v1/complaint-attachments/{attachment}/file',
    'GET api/v1/documents/{document}/file',
    'GET api/v1/exports/{export}/file',          // P10-Q4: the requester's export (re-checked at download)
    'GET api/v1/handovers/{handover}/print-file', // FG-A3: the handover print (re-checked at open)
    'GET api/v1/files/contracts/{contract}',
    'GET api/v1/files/contracts/{contract}/photos/{photo}',
    'GET api/v1/files/employee-photos/{employee}',
    'GET api/v1/letters/{type}/{id}/pdf',
    'GET api/v1/inventory-counts/{count}/form.{format}', // RM-R6: the room count form (PDF / Word), from pdf-link / docx-link
    'GET api/v1/correspondence-attachments/{attachment}/file', // from …/attachments/{a}/link (fresh access check at open)
    'GET api/v1/trainings/{training}/certificate', // T2: from trainings/{id}/certificate-link (re-checked at open)
    'GET api/v1/candidates/{candidate}/cv-file', // R4: from the candidate's CV link (re-checked at open)
];

/** Authenticated routes that must stay usable while the temporary password has not been changed. */
const BEFORE_PASSWORD_CHANGE_ROUTES = [
    'POST api/v1/auth/change-password',
    'POST api/v1/auth/logout-all',
    'GET api/v1/auth/me',
    'PATCH api/v1/auth/me/locale',
];

const DEVICE_ROUTES = [
    // ZKTeco ADMS push: authenticated by the registered device serial number (+ optional IP allow-list).
    'GET iclock/cdata', 'POST iclock/cdata', 'GET iclock/cdata.aspx', 'POST iclock/cdata.aspx',
    'POST iclock/devicecmd', 'POST iclock/devicecmd.aspx', 'GET iclock/getrequest', 'GET iclock/getrequest.aspx',
];

/** @return list<array{key: string, method: string, uri: string, route: RouteDefinition}> */
function apiRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1') && ! str_starts_with($route->uri(), 'iclock')) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[] = ['key' => "{$method} {$route->uri()}", 'method' => $method, 'uri' => $route->uri(), 'route' => $route];
        }
    }

    return $routes;
}

/** @param  list<string>  $needles */
function hasMiddleware(RouteDefinition $route, array $needles): bool
{
    foreach ($route->gatherMiddleware() as $middleware) {
        foreach ($needles as $needle) {
            if (is_string($middleware) && str_contains($middleware, $needle)) {
                return true;
            }
        }
    }

    return false;
}

function placeholderUri(string $uri): string
{
    return '/'.preg_replace_callback('/\{(\w+)\??\}/', fn (array $m): string => $m[1] === 'type' ? 'thank_you' : '019a0000-0000-7000-8000-000000000000', $uri);
}

it('finds the API routes and the allow-lists match real routes', function () {
    $keys = array_column(apiRoutes(), 'key');

    expect(count($keys))->toBeGreaterThan(250);

    foreach ([...PUBLIC_API_ROUTES, ...SIGNED_API_ROUTES, ...BEFORE_PASSWORD_CHANGE_ROUTES, ...DEVICE_ROUTES] as $allowed) {
        expect($keys)->toContain($allowed); // a stale allow-list entry fails here
    }
});

it('protects every API route with auth:sanctum and account.usable unless allow-listed', function () {
    $missingAuth = [];
    $missingUsable = [];

    foreach (apiRoutes() as ['key' => $key, 'route' => $route]) {
        if (in_array($key, [...PUBLIC_API_ROUTES, ...SIGNED_API_ROUTES, ...DEVICE_ROUTES], true)) {
            continue;
        }

        if (! hasMiddleware($route, ['auth:sanctum', 'Authenticate:sanctum'])) {
            $missingAuth[] = $key;
        }

        if (! in_array($key, BEFORE_PASSWORD_CHANGE_ROUTES, true) && ! hasMiddleware($route, ['account.usable', 'EnsureAccountIsUsable'])) {
            $missingUsable[] = $key;
        }
    }

    expect($missingAuth)->toBe([])->and($missingUsable)->toBe([]);
});

it('answers 401 without a token on every authenticated route', function () {
    $wrong = [];

    foreach (apiRoutes() as ['key' => $key, 'method' => $method, 'uri' => $uri]) {
        if (in_array($key, [...PUBLIC_API_ROUTES, ...SIGNED_API_ROUTES, ...DEVICE_ROUTES], true)) {
            continue;
        }

        $status = $this->json($method, placeholderUri($uri))->status();

        if ($status !== 401) {
            $wrong[] = "{$key} → {$status}";
        }
    }

    expect($wrong)->toBe([]);
});

// OBS-1 (owner, 2026-11-23): every /api request answers JSON whatever the Accept header. A client that sends no
// Accept header, an empty one, curl's "any type" or a browser's text/html still gets a 401 JSON body, never a
// redirect to a login page or a 500.
/** `null` removes the header the test client would otherwise default to (text/html). */
const NON_JSON_ACCEPT_HEADERS = ['none' => null, 'empty' => '', 'any' => '*/*', 'browser' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'];

it('answers 401 JSON without a token on every authenticated route, whatever the Accept header (OBS-1)', function () {
    $wrong = [];

    foreach (apiRoutes() as ['key' => $key, 'method' => $method, 'uri' => $uri]) {
        if (in_array($key, [...PUBLIC_API_ROUTES, ...SIGNED_API_ROUTES, ...DEVICE_ROUTES], true) || str_starts_with($uri, 'iclock')) {
            continue;
        }

        foreach (NON_JSON_ACCEPT_HEADERS as $label => $accept) {
            $response = $this->call($method, placeholderUri($uri), [], [], [], ['HTTP_ACCEPT' => $accept]);
            $json = str_contains((string) $response->headers->get('Content-Type'), 'json') && is_array(json_decode((string) $response->getContent(), true));

            if ($response->getStatusCode() !== 401 || ! $json) {
                $wrong[] = "{$key} (Accept: {$label}) → {$response->getStatusCode()} ".($json ? 'JSON ' : 'not JSON ').mb_substr((string) $response->getContent(), 0, 120);
            }
        }
    }

    expect($wrong)->toBe([]);
});

// Route-model binding runs before the signature check, so an unknown id answers 404 (a real one with a forged
// signature answers 403, covered in each module's tests). Either way: never the file.
it('never serves a signed route without a valid signature', function () {
    $wrong = [];

    foreach (SIGNED_API_ROUTES as $key) {
        [$method, $uri] = explode(' ', $key, 2);
        $status = $this->json($method, placeholderUri($uri).'?expires=9999999999&signature=forged')->status();

        if (! in_array($status, [403, 404], true)) {
            $wrong[] = "{$key} → {$status}";
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps the signature check on the signed routes and nothing else public', function () {
    foreach (apiRoutes() as ['key' => $key, 'route' => $route]) {
        if (in_array($key, SIGNED_API_ROUTES, true)) {
            expect(hasMiddleware($route, ['signed', 'ValidateSignature']))->toBeTrue("{$key} lost its signature check");
        }
    }
});

it('keeps device push off by default (404) and, once enabled, refuses an unknown serial number', function () {
    $this->get('/iclock/cdata?SN=UNKNOWN0001&options=all')->assertNotFound();

    config(['hr.attendance.device_push_enabled' => true]);
    $this->get('/iclock/cdata?SN=UNKNOWN0001&options=all')->assertForbidden();
    $this->get('/iclock/getrequest?SN=UNKNOWN0001')->assertForbidden();
});
