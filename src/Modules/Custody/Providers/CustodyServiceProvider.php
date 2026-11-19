<?php

declare(strict_types=1);

namespace Modules\Custody\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

final class CustodyServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
