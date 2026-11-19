<?php

declare(strict_types=1);

namespace Modules\Attendance\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class AttendanceServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
