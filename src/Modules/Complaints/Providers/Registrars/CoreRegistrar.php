<?php

declare(strict_types=1);

namespace Modules\Complaints\Providers\Registrars;

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Foundation\Application;
use Modules\Complaints\Console\ProcessOverdueComplaintsCommand;
use Modules\Complaints\Console\ReencryptComplaintsCommand;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Shared\Providers\Registrars\Registrar;

/** Core complaints feature (slave1): the visibility contract binding and the overdue command. */
final class CoreRegistrar implements Registrar
{
    public function register(Application $app): void
    {
        $app->bind(ComplaintVisibility::class, ComplaintVisibilityService::class);
    }

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            ConsoleApplication::starting(function (ConsoleApplication $artisan): void {
                $artisan->resolveCommands([ProcessOverdueComplaintsCommand::class, ReencryptComplaintsCommand::class]);
            });
        }
    }
}
