<?php

declare(strict_types=1);

namespace Modules\Correspondence\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

final class CorrespondenceServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
