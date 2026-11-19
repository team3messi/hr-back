<?php

declare(strict_types=1);

namespace Modules\Identity\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class IdentityServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
