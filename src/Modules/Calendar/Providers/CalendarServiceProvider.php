<?php

declare(strict_types=1);

namespace Modules\Calendar\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class CalendarServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
