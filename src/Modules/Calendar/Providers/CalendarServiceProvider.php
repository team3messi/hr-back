<?php

declare(strict_types=1);

namespace Modules\Calendar\Providers;

use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Policies\EmployeeSchedulePolicy;
use Modules\Calendar\Policies\HolidayPolicy;
use Modules\Calendar\Policies\ScheduleAssignmentPolicy;
use Modules\Calendar\Policies\ScheduleOverridePolicy;
use Modules\Calendar\Policies\WorkSchedulePolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class CalendarServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Gate::policy(WorkSchedule::class, WorkSchedulePolicy::class);
        Gate::policy(ScheduleAssignment::class, ScheduleAssignmentPolicy::class);
        Gate::policy(ScheduleOverride::class, ScheduleOverridePolicy::class);
        Gate::policy(Holiday::class, HolidayPolicy::class);
        Gate::define(EmployeeSchedulePolicy::ABILITY, [EmployeeSchedulePolicy::class, 'view']);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
