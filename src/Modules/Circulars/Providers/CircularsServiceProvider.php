<?php

declare(strict_types=1);

namespace Modules\Circulars\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

final class CircularsServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
