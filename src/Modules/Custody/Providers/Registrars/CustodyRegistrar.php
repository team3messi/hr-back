<?php

declare(strict_types=1);

namespace Modules\Custody\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Custody\Console\ProcessInventoryCountsCommand;
use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Events\RoomCountDifferencesFound;
use Modules\Custody\Listeners\NotifyRoomCountDifferences;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Custody\Services\CustodyRecords;
use Modules\Shared\Providers\Registrars\Registrar;

/** Custody (worker 3): the CustodyRegistry binding, the daily count command and the custody abilities. */
final class CustodyRegistrar implements Registrar
{
    public function register(Application $app): void
    {
        $app->bind(CustodyRegistry::class, CustodyRecords::class);
    }

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([ProcessInventoryCountsCommand::class]);
            });
        }

        Event::listen(RoomCountDifferencesFound::class, NotifyRoomCountDifferences::class); // R6: room count differences → HR

        Gate::define(CustodyPolicy::VIEW_EMPLOYEE, [CustodyPolicy::class, 'viewEmployee']);
        Gate::define(CustodyPolicy::VIEW_DEPARTMENT, [CustodyPolicy::class, 'viewDepartment']);
        Gate::define(CustodyPolicy::APPOINT_FOLLOWER, [CustodyPolicy::class, 'appointFollower']);
        Gate::define(CustodyPolicy::VIEW_COUNT, [CustodyPolicy::class, 'viewCount']);
        Gate::define(CustodyPolicy::FILL_COUNT, [CustodyPolicy::class, 'fillCount']);
        Gate::define(CustodyPolicy::TERMINATION_CHECKS, [CustodyPolicy::class, 'terminationChecks']);
        Gate::define(CustodyPolicy::VIEW_RECORD, [CustodyPolicy::class, 'viewRecord']);
        Gate::define(CustodyPolicy::LIST_ALL, [CustodyPolicy::class, 'listAll']);
        Gate::define(CustodyPolicy::LIST_RETURNS, [CustodyPolicy::class, 'listReturns']);
    }
}
