<?php

declare(strict_types=1);

namespace Modules\HrImports\Providers;

use Modules\HrImports\Console\PruneHrImportsCommand;
use Modules\Shared\Providers\ModuleServiceProvider;

/** HR go-live imports: employees, opening leave balances, current contracts. */
final class HrImportsServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([PruneHrImportsCommand::class]);
        }
    }
}
