<?php

declare(strict_types=1);

/*
 * The OpenAPI contract check skips closure routes (test-only probes). That is safe only while no REAL api/v1 route is
 * a closure: every endpoint is a controller action, so it is documented and contract-checked.
 */

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

it('has no closure routes under api/v1 (each endpoint is a controller action, so the contract check covers it)', function () {
    $closures = collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/') && $route->getActionName() === 'Closure')
        ->map(fn (Route $route): string => implode('|', $route->methods()).' '.$route->uri())
        ->values()
        ->all();

    expect($closures)->toBe([], 'closure routes under api/v1 escape the OpenAPI contract check: '.implode(', ', $closures));
});
