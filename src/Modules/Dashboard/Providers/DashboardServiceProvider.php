<?php

declare(strict_types=1);

namespace Modules\Dashboard\Providers;

use Modules\Dashboard\OpenApi\MyHomeOpenApi;
use Modules\Shared\Providers\ModuleServiceProvider;

/**
 * F1: the dashboard, one set of counters per account type, each read from the list it links to.
 */
final class DashboardServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        // V45: me/home's documented parts are the parts' own endpoints' `data` schemas.
        MyHomeOpenApi::register();
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
