<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;

/*
|--------------------------------------------------------------------------
| Lightweight architecture rules (CLAUDE.md, section C, convention 6)
|--------------------------------------------------------------------------
|
| Modules are discovered from src/Modules, so every new module is checked
| automatically without editing this file.
|
*/

/** @return list<string> */
function modules(): array
{
    $dirs = glob(__DIR__.'/../../src/Modules/*', GLOB_ONLYDIR) ?: [];

    return array_map('basename', $dirs);
}

arch('all module code uses strict types')
    ->expect('Modules')
    ->toUseStrictTypes();

arch('no debug helpers in module code')
    ->expect('Modules')
    ->not->toUse(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'var_export', 'die', 'exit']);

arch('no debug helpers in app code')
    ->expect('App')
    ->not->toUse(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'var_export', 'die', 'exit']);

foreach (modules() as $module) {
    $base = "Modules\\{$module}";

    arch("{$module}: controllers are thin (no DB facade, Controller suffix)")
        ->expect("{$base}\\Http\\Controllers")
        ->toHaveSuffix('Controller')
        ->not->toUse('Illuminate\Support\Facades\DB');

    arch("{$module}: models extend Eloquent Model")
        ->expect("{$base}\\Models")
        ->classes()
        ->toExtend(Model::class);

    arch("{$module}: form requests extend FormRequest")
        ->expect("{$base}\\Http\\Requests")
        ->classes()
        ->toExtend(FormRequest::class);

    arch("{$module}: resources extend JsonResource")
        ->expect("{$base}\\Http\\Resources")
        ->classes()
        ->toExtend(JsonResource::class);

    arch("{$module}: actions expose a handle() method")
        ->expect("{$base}\\Actions")
        ->classes()
        ->toHaveMethod('handle');
}
