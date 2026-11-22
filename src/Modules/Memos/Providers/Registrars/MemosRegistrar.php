<?php

declare(strict_types=1);

namespace Modules\Memos\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Memos\Listeners\CancelMemosOnTermination;
use Modules\Shared\Providers\Registrars\Registrar;

/** Worker 3 (memos): reactions to other modules. */
final class MemosRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Event::listen(EmployeeTerminated::class, [CancelMemosOnTermination::class, 'handle']);
    }
}
