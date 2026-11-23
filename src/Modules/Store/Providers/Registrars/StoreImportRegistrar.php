<?php

declare(strict_types=1);

namespace Modules\Store\Providers\Registrars;

use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Modules\Shared\Providers\Registrars\Registrar;
use Modules\Store\Console\PruneStoreImportsCommand;

/** Store-workbook import (slave1): the expiry sweep command (scheduled by the lead). */
final class StoreImportRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            Artisan::starting(function (Artisan $artisan): void {
                $artisan->resolveCommands([PruneStoreImportsCommand::class]);
            });
        }
    }
}
