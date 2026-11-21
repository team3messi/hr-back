<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Modules\Shared\Console\ProductionCheckCommand;
use Modules\Shared\Services\Settings;

final class SharedServiceProvider extends ModuleServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        Settings::class => Settings::class,
    ];

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([ProductionCheckCommand::class]); // H-22: run by the deploy before switching traffic
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
