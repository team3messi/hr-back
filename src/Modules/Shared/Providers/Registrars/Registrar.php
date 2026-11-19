<?php

declare(strict_types=1);

namespace Modules\Shared\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;

/**
 * One per feature (owned by one worker): register commands, bindings and event listeners in it instead of editing
 * the module's service provider. Files must be named *Registrar.php in the module's Providers/Registrars folder.
 */
interface Registrar
{
    public function register(Application $app): void;

    public function boot(Application $app): void;
}
