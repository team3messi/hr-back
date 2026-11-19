<?php

declare(strict_types=1);

namespace Modules\Contracts\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Modules\Contracts\Console\ProcessContractRenewalsCommand;
use Modules\Shared\Providers\Registrars\Registrar;

final class RenewalsRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([ProcessContractRenewalsCommand::class]);
            });
        }
    }
}
