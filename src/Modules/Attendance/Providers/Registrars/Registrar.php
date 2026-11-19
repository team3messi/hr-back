<?php

declare(strict_types=1);

namespace Modules\Attendance\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;

/**
 * One per feature (owned by one worker): register commands, bindings and event listeners here instead of
 * editing AttendanceServiceProvider. Files must be named *Registrar.php in this folder.
 */
interface Registrar
{
    public function register(Application $app): void;

    public function boot(Application $app): void;
}
