<?php

declare(strict_types=1);

namespace Modules\Store\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

final class StoreServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
