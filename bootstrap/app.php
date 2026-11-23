<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Identity\Http\Middleware\EnsureAccountIsUsable;
use Modules\Shared\Http\Middleware\CanonicalizeUuids;
use Modules\Shared\Http\Middleware\SetLocaleFromHeader;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [CanonicalizeUuids::class], append: [SetLocaleFromHeader::class]);
        // G-47: UUIDs are canonicalized before route-model binding (and so before authorization and validation).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: CanonicalizeUuids::class);
        $middleware->alias(['account.usable' => EnsureAccountIsUsable::class]);
        // OBS-1: a pure JSON API never redirects guests (there is no login page): /api/* answers a JSON 401 whatever the
        // Accept header (the exception handler renders JSON for api/*).
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A misconfigured calendar (every day a weekend or holiday) is a business problem, not a crash.
        $exceptions->render(fn (NoWorkingDayFound $e) => response()->json([
            'message' => __('calendar.no_working_day'),
            'code' => 'no_working_day',
        ], 422));
    })->create();
