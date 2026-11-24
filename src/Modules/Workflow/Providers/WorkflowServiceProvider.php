<?php

declare(strict_types=1);

namespace Modules\Workflow\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Organization\Models\Department;
use Modules\Shared\Providers\ModuleServiceProvider;
use Modules\Workflow\Console\ProcessApprovalDeadlinesCommand;
use Modules\Workflow\Console\RerouteStepsForV29Command;
use Modules\Workflow\Contracts\AbsenceChecker;
use Modules\Workflow\Listeners\RerouteOnOrganizationChange;
use Modules\Workflow\Listeners\RevokeDelegationsOnTermination;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Models\Delegation;
use Modules\Workflow\Policies\ApprovalChainPolicy;
use Modules\Workflow\Policies\ApprovalInstanceStepPolicy;
use Modules\Workflow\Policies\DelegationPolicy;
use Modules\Workflow\Services\NeverAbsent;

final class WorkflowServiceProvider extends ModuleServiceProvider
{
    /** The Leave module rebinds AbsenceChecker with the real leave-based implementation (wave B). */
    public function register(): void
    {
        $this->app->bindIf(AbsenceChecker::class, NeverAbsent::class);
    }

    public function boot(): void
    {
        parent::boot();

        Gate::policy(ApprovalChain::class, ApprovalChainPolicy::class);
        Gate::policy(ApprovalInstanceStep::class, ApprovalInstanceStepPolicy::class);
        Gate::policy(Delegation::class, DelegationPolicy::class);

        // Re-resolve pending manager steps as soon as their manager is replaced or terminated.
        Department::updated(fn (Department $department) => app(RerouteOnOrganizationChange::class)->departmentUpdated($department));
        Event::listen(EmployeeTerminated::class, [RerouteOnOrganizationChange::class, 'employeeTerminated']);
        Event::listen(ProtectedRolesChanged::class, [RerouteOnOrganizationChange::class, 'protectedRolesChanged']); // L-V29d
        Event::listen(EmployeeTerminated::class, [RevokeDelegationsOnTermination::class, 'handle']); // Q-CL2

        if ($this->app->runningInConsole()) {
            $this->commands([ProcessApprovalDeadlinesCommand::class, RerouteStepsForV29Command::class]);
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
