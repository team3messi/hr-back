<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Identity\Http\Middleware\EnsureAccountIsUsable;
use Modules\Shared\Http\Middleware\CanonicalizeUuids;
use Modules\Shared\Http\Middleware\EnsureRecordVisible;
use Modules\Shared\Http\Middleware\JsonUnescapedUnicode;
use Modules\Shared\Http\Middleware\SecurityHeaders;
use Modules\Shared\Http\Middleware\SetLocaleFromHeader;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // V28: the API language (Accept-Language, default en) and UTF-8 JSON for every answer, unmatched routes included.
        $middleware->append([SetLocaleFromHeader::class, JsonUnescapedUnicode::class]);
        // RC-04: nosniff / no-referrer / no framing on every API answer (a header the response set is kept).
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: [CanonicalizeUuids::class]);
        // G-47: UUIDs are canonicalized before route-model binding (and so before authorization and validation).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: CanonicalizeUuids::class);
        // A.18: `visible:<route parameter>[,<ability>]` → 404 for a record the caller may not see, on every action
        // route; after route-model binding (it reads the bound record), before the form request (403 / 422).
        // One alias() call: Laravel replaces (does not merge) the custom aliases on every call.
        $middleware->alias(['account.usable' => EnsureAccountIsUsable::class, 'visible' => EnsureRecordVisible::class]);
        $middleware->appendToPriorityList(SubstituteBindings::class, EnsureRecordVisible::class);
        // OBS-1: a pure JSON API never redirects guests (there is no login page): /api/* answers a JSON 401 whatever the
        // Accept header (the exception handler renders JSON for api/*).
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // L-V28a: a record lookup that finds nothing answers a generic, translated 404: never the model class or the id.
        // The framework turns ModelNotFoundException into NotFoundHttpException before these callbacks run.
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => ($e->getPrevious() instanceof ModelNotFoundException)
            && ($request->is('api/*') || $request->expectsJson())
            ? response()->json(['message' => __('http.not_found')], 404)
            : null);

        // A misconfigured calendar (every day a weekend or holiday) is a business problem, not a crash.
        $exceptions->render(fn (NoWorkingDayFound $e) => response()->json([
            'message' => __('calendar.no_working_day'),
            'code' => 'no_working_day',
        ], 422));
    })->create();
