<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Hexagonal architecture rules (CLAUDE.md, section C)
|--------------------------------------------------------------------------
|
| Modules are discovered from src/, so every new module is checked
| automatically without editing this file.
|
*/

/** @return list<string> */
function hexagonalModules(): array
{
    $dirs = glob(__DIR__.'/../../src/*', GLOB_ONLYDIR) ?: [];

    return array_map('basename', $dirs);
}

/** Framework code that must never appear in Domain or Application. */
const FRAMEWORK_NAMESPACES = [
    'Illuminate',
    'Laravel',
    'Carbon',
    'Spatie',
    'Dedoc',
    'App',
    'Database',
];

/** Laravel global helpers that hide framework or time dependencies. */
const FRAMEWORK_HELPERS = [
    'now', 'today', 'config', 'app', 'env', 'resolve', 'event', 'dispatch',
    'request', 'response', 'auth', 'cache', 'session', 'logger', 'info',
    'trans', '__', 'collect', 'abort', 'redirect', 'view', 'url', 'route',
];

/** Debug helpers that must never be committed anywhere in src/. */
const DEBUG_HELPERS = ['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'var_export', 'die', 'exit'];

foreach (hexagonalModules() as $module) {
    $base = "HR\\{$module}";

    arch("{$module}: Domain is 100% pure PHP")
        ->expect("{$base}\\Domain")
        ->not->toUse([...FRAMEWORK_NAMESPACES, ...FRAMEWORK_HELPERS]);

    arch("{$module}: Domain does not depend on outer layers")
        ->expect("{$base}\\Domain")
        ->not->toUse(array_merge(...array_map(
            fn (string $m) => ["HR\\{$m}\\Application", "HR\\{$m}\\Infrastructure"],
            hexagonalModules(),
        )));

    arch("{$module}: Application is pure PHP")
        ->expect("{$base}\\Application")
        ->not->toUse([...FRAMEWORK_NAMESPACES, ...FRAMEWORK_HELPERS]);

    arch("{$module}: Application does not depend on Infrastructure")
        ->expect("{$base}\\Application")
        ->not->toUse(array_map(fn (string $m) => "HR\\{$m}\\Infrastructure", hexagonalModules()));

    arch("{$module}: Eloquent models never leave Persistence (controllers go through use cases)")
        ->expect("{$base}\\Infrastructure\\Http")
        ->not->toUse("{$base}\\Infrastructure\\Persistence");

    $otherModules = array_values(array_diff(hexagonalModules(), [$module, 'Shared']));

    if ($otherModules !== []) {
        arch("{$module}: does not reach into other modules' Infrastructure")
            ->expect($base)
            ->not->toUse(array_map(fn (string $m) => "HR\\{$m}\\Infrastructure", $otherModules));
    }
}

$featureModules = array_values(array_diff(hexagonalModules(), ['Shared']));

if ($featureModules !== []) {
    arch('Shared kernel does not depend on feature modules')
        ->expect('HR\\Shared')
        ->not->toUse(array_map(fn (string $m) => "HR\\{$m}", $featureModules));
}

arch('all source code uses strict types')
    ->expect('HR')
    ->toUseStrictTypes();

arch('no debug helpers in source code')
    ->expect('HR')
    ->not->toUse(DEBUG_HELPERS);
