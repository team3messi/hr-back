<?php

declare(strict_types=1);

namespace Modules\Organization\Providers;

use Illuminate\Support\Facades\Gate;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Organization\Policies\DepartmentPolicy;
use Modules\Organization\Policies\JobTitlePolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class OrganizationServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Gate::policy(Department::class, DepartmentPolicy::class);
        Gate::policy(JobTitle::class, JobTitlePolicy::class);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
