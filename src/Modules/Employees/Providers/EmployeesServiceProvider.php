<?php

declare(strict_types=1);

namespace Modules\Employees\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Employees\Events\TerminationRequestDecided;
use Modules\Employees\Events\TerminationRequested;
use Modules\Employees\Listeners\NotifyTerminationRequests;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Employees\OpenApi\EmployeeOverviewOpenApi;
use Modules\Employees\Policies\ContractPolicy;
use Modules\Employees\Policies\EmployeePolicy;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Shared\Providers\ModuleServiceProvider;

final class EmployeesServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Route::model('employmentType', EmploymentTypeRecord::class);

        Gate::policy(Employee::class, EmployeePolicy::class);
        // W-2: the overview's documented parts are the parts' own endpoints' `data` schemas.
        EmployeeOverviewOpenApi::register();
        Gate::policy(Contract::class, ContractPolicy::class);

        Event::listen(TerminationRequested::class, [NotifyTerminationRequests::class, 'submitted']);
        Event::listen(TerminationRequestDecided::class, [NotifyTerminationRequests::class, 'decided']);
        Event::listen(ProtectedRolesChanged::class, [NotifyTerminationRequests::class, 'seatFilled']);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
