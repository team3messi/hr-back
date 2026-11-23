<?php

declare(strict_types=1);

namespace Modules\Correspondence\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Modules\Correspondence\Console\SendCorrespondenceRemindersCommand;
use Modules\Shared\Providers\Registrars\Registrar;

/** Correspondence (worker 3): the daily reminder command (scheduled by the lead). */
final class CorrespondenceRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([SendCorrespondenceRemindersCommand::class]);
            });
        }
    }
}
