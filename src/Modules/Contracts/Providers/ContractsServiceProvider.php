<?php

declare(strict_types=1);

namespace Modules\Contracts\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

final class ContractsServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
