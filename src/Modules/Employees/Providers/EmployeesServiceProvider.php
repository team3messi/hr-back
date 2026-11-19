<?php

declare(strict_types=1);

namespace Modules\Employees\Providers;

use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Policies\ContractPolicy;
use Modules\Employees\Policies\EmployeePolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class EmployeesServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(Contract::class, ContractPolicy::class);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
