<?php

declare(strict_types=1);

namespace Modules\Memos\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

final class MemosServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
