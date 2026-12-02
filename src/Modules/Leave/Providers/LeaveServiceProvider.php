<?php

declare(strict_types=1);

namespace Modules\Leave\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Calendar\Models\Holiday;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Leave\Console\AccrueMonthlyCommand;
use Modules\Leave\Console\CarryOverCommand;
use Modules\Leave\Console\CompleteLeaveCommand;
use Modules\Leave\Console\GrantYearlyCommand;
use Modules\Leave\Console\YearEndReminderCommand;
use Modules\Leave\Listeners\LeaveEventSubscriber;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Policies\LeaveBalancePolicy;
use Modules\Leave\Policies\LeaveRequestPolicy;
use Modules\Leave\Policies\LeaveTypePolicy;
use Modules\Leave\Services\LeaveAbsenceChecker;
use Modules\Shared\Events\SettingChanged;
use Modules\Shared\Providers\ModuleServiceProvider;
use Modules\Workflow\Contracts\AbsenceChecker;
use Modules\Workflow\Events\StepActivated;

final class LeaveServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        // R19: the real leave-based absence check (Workflow binds NeverAbsent only if nothing else is bound).
        $this->app->bind(AbsenceChecker::class, LeaveAbsenceChecker::class);
    }

    public function boot(): void
    {
        parent::boot();

        Route::model('payout', LeaveYearEndChoice::class);
        Gate::policy(LeaveType::class, LeaveTypePolicy::class);
        Gate::policy(LeaveRequest::class, LeaveRequestPolicy::class);
        Gate::define(LeaveRequestPolicy::CALENDAR, [LeaveRequestPolicy::class, 'calendar']);

        Event::listen('eloquent.saved: '.Holiday::class, [LeaveEventSubscriber::class, 'holidaySaved']);
        Event::listen(SettingChanged::class, [LeaveEventSubscriber::class, 'settingChanged']);
        Event::listen(EmployeeTerminated::class, [LeaveEventSubscriber::class, 'employeeTerminated']);
        Event::listen(StepActivated::class, [LeaveEventSubscriber::class, 'stepActivated']);
        Gate::define(LeaveBalancePolicy::VIEW, [LeaveBalancePolicy::class, 'view']);
        Gate::define(LeaveBalancePolicy::MANAGE, [LeaveBalancePolicy::class, 'manage']);
        Gate::define(LeaveBalancePolicy::VIEW_TEAM, [LeaveBalancePolicy::class, 'viewTeam']);
        Gate::define(LeaveBalancePolicy::QUOTE, [LeaveBalancePolicy::class, 'quote']);
        Gate::define(LeaveBalancePolicy::CHOOSE_YEAR_END, [LeaveBalancePolicy::class, 'chooseYearEnd']);
        Gate::define(LeaveBalancePolicy::VIEW_PAYOUTS, [LeaveBalancePolicy::class, 'viewPayouts']);

        if ($this->app->runningInConsole()) {
            $this->commands([
                AccrueMonthlyCommand::class,
                GrantYearlyCommand::class,
                CarryOverCommand::class,
                YearEndReminderCommand::class,
                CompleteLeaveCommand::class,
            ]);
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
