<?php

declare(strict_types=1);

namespace Modules\Organization\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class OrganizationServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
