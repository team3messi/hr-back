<?php

declare(strict_types=1);

namespace Modules\Attendance\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Actions\CancelCorrectionsOnTermination;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Employees\Events\EmployeeTerminated;

/**
 * Worker 3's feature (fingerprint corrections, HR manual punches, attendance views): registers the named
 * attendance abilities (T6) and cancels pending corrections on termination (E6). The correction model uses
 * #[UsePolicy]; notifications live in the Notifications module.
 */
final class CorrectionRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::define(AttendanceViewPolicy::VIEW_EMPLOYEE, [AttendanceViewPolicy::class, 'viewEmployee']);
        Gate::define(AttendanceViewPolicy::VIEW_DEPARTMENT, [AttendanceViewPolicy::class, 'viewDepartment']);
        Gate::define(AttendanceViewPolicy::MANAGE_PUNCHES, [AttendanceViewPolicy::class, 'managePunches']);

        Event::listen(EmployeeTerminated::class, [CancelCorrectionsOnTermination::class, 'handle']);
    }
}
