<?php

declare(strict_types=1);

namespace Modules\Store\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Shared\Providers\Registrars\Registrar;
use Modules\Store\Actions\HandleRequesterTermination;
use Modules\Store\Console\SendHandoverRemindersCommand;
use Modules\Store\Events\StoreImportApplied;
use Modules\Store\Listeners\SendStoreImportNotifications;

/** Reactions to other modules; the daily handover-acknowledgment reminder command. */
final class StoreRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([SendHandoverRemindersCommand::class]);
            });
        }

        Event::listen(EmployeeTerminated::class, function (EmployeeTerminated $event): void {
            app(HandleRequesterTermination::class)->handle($event->employeeId);
        });
        Event::listen(StoreImportApplied::class, SendStoreImportNotifications::class);
    }
}
