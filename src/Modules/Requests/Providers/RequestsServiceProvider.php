<?php

declare(strict_types=1);

namespace Modules\Requests\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class RequestsServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
