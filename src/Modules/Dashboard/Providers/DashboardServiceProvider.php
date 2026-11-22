<?php

declare(strict_types=1);

namespace Modules\Dashboard\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

/**
 * Phase 11 §2 (F1): the dashboard, one set of counters per account type, each read from the list it links to.
 */
final class DashboardServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
