<?php

declare(strict_types=1);

namespace Modules\Clearance\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Clearance\Console\SendClearanceRemindersCommand;
use Modules\Clearance\Events\ClearanceCompleted;
use Modules\Clearance\Events\ClearanceOpened;
use Modules\Clearance\Events\ClearanceReminderDue;
use Modules\Clearance\Listeners\ClearanceTerminationListener;
use Modules\Clearance\Listeners\SendClearanceNotifications;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Services\ClearanceAccess;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Shared\Providers\Registrars\Registrar;

/**
 * Clearance reactions: the clearance:remind command (scheduled daily); the termination opens the clearance; the custody flows close (or, for a custody
 * found later, add) custody items inside their own transaction; appointing another custody follower / reassigning an
 * evaluation closes those items; notifications.
 */
final class ClearanceRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        // A.18: who may see a clearance (it is in their list, or they may act on it; the actions' own check), for the
        // `visible` middleware on its action routes: anyone else gets 404.
        Gate::define(ClearanceAccess::VIEW, function (User $user, Clearance $clearance) use ($app): bool {
            $access = $app->make(ClearanceAccess::class);

            return $access->mayList($user) || $access->mayAct($user, $clearance);
        });

        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([SendClearanceRemindersCommand::class]);
            });
        }

        Event::listen(EmployeeTerminated::class, ClearanceTerminationListener::class);
        Event::listen(ClearanceOpened::class, [SendClearanceNotifications::class, 'opened']);
        Event::listen(ClearanceCompleted::class, [SendClearanceNotifications::class, 'completed']);
        Event::listen(ClearanceReminderDue::class, [SendClearanceNotifications::class, 'reminder']);

        CustodyRecord::created(function (CustodyRecord $record): void {
            app(ClearanceItems::class)->custodyOpened($record);
        });
        DepartmentCustodyFollower::updated(function (DepartmentCustodyFollower $follower): void {
            if ($follower->wasChanged('employee_id')) {
                app(ClearanceItems::class)->released($follower, Auth::id() === null ? null : (string) Auth::id());
            }
        });
        DepartmentCustodyFollower::deleted(function (DepartmentCustodyFollower $follower): void {
            app(ClearanceItems::class)->released($follower, Auth::id() === null ? null : (string) Auth::id());
        });
        EmployeeEvaluation::updated(function (EmployeeEvaluation $evaluation): void {
            if ($evaluation->wasChanged('evaluator_employee_id') || ($evaluation->wasChanged('status') && $evaluation->status !== EvaluationStatus::Draft)) {
                app(ClearanceItems::class)->released($evaluation, Auth::id() === null ? null : (string) Auth::id());
            }
        });
        CustodyRecord::updated(function (CustodyRecord $record): void {
            if ($record->wasChanged('status') && $record->getOriginal('status') === CustodyStatus::Open) {
                app(ClearanceItems::class)->custodyClosed($record, $record->closed_by_user_id);
            }
        });
    }
}
