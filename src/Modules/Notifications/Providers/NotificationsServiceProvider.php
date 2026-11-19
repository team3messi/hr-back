<?php

declare(strict_types=1);

namespace Modules\Notifications\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class NotificationsServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
