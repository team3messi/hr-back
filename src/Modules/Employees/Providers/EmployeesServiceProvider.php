<?php

declare(strict_types=1);

namespace Modules\Employees\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class EmployeesServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
