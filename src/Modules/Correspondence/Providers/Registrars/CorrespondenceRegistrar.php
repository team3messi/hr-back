<?php

declare(strict_types=1);

namespace Modules\Correspondence\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Modules\Correspondence\Console\SendCorrespondenceRemindersCommand;
use Modules\Shared\Providers\Registrars\Registrar;

/** Correspondence: the daily reminder command (scheduled in the console routes). */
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
