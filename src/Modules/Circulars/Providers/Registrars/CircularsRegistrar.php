<?php

declare(strict_types=1);

namespace Modules\Circulars\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Modules\Circulars\Console\SendAcknowledgmentRemindersCommand;
use Modules\Circulars\Contracts\AcknowledgmentStats;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Policies\CircularPolicy;
use Modules\Circulars\Services\CircularAcknowledgmentStats;
use Modules\Shared\Providers\Registrars\Registrar;

final class CircularsRegistrar implements Registrar
{
    public function register(Application $app): void
    {
        $app->bind(AcknowledgmentStats::class, CircularAcknowledgmentStats::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(Circular::class, CircularPolicy::class);

        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([SendAcknowledgmentRemindersCommand::class]);
            });
        }
    }
}
