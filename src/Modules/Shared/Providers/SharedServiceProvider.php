<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Modules\Shared\Services\Settings;

final class SharedServiceProvider extends ModuleServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        Settings::class => Settings::class,
    ];

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
