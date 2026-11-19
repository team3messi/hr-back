<?php

declare(strict_types=1);

namespace Modules\Complaints\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

/**
 * Complaints (Phase 5). Built by two workers: each feature registers its bindings / commands / listeners in
 * Providers/Registrars/*Registrar.php and its routes in routes/*.php.
 */
final class ComplaintsServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
