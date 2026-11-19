<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Base provider for every module: mounts the module's own routes.php under /api/v1
 * with the `api` middleware group. Modules register policies and events in boot().
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /** Absolute path of the module root (the folder that contains routes.php). */
    abstract protected function modulePath(): string;

    public function boot(): void
    {
        $routes = $this->modulePath().'/routes.php';

        if (! $this->app->routesAreCached() && is_file($routes)) {
            Route::prefix('api/v1')->middleware('api')->group($routes);
        }
    }
}
