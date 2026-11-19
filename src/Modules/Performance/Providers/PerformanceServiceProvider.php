<?php

declare(strict_types=1);

namespace Modules\Performance\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

/**
 * Monthly employee evaluations (Phase 6). Each feature registers its bindings / commands / listeners in
 * Providers/Registrars/*Registrar.php and its routes in routes/*.php.
 */
final class PerformanceServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
