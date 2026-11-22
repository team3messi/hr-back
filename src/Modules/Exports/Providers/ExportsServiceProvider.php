<?php

declare(strict_types=1);

namespace Modules\Exports\Providers;

use Modules\Exports\Console\ExpireExportsCommand;
use Modules\Shared\Providers\ModuleServiceProvider;

/**
 * Phase 10 exports (PHASE_10_PLAN §6 / §6b): queued Excel / PDF exports of the existing lists, built by dispatching each
 * list's own route as the requester (same scope, filters and masking), plus the Deputy CEO's complaint counts.
 */
final class ExportsServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireExportsCommand::class]);
        }
    }
}
