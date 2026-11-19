<?php

declare(strict_types=1);

namespace Modules\Leave\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class LeaveServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
