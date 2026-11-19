<?php

declare(strict_types=1);

namespace Modules\Requests\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Requests\Listeners\CancelNeedsOnTermination;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Policies\AdministrativeNeedPolicy;
use Modules\Requests\Policies\FaultReportPolicy;
use Modules\Requests\Policies\RequestAttachmentPolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class RequestsServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Gate::policy(AdministrativeNeed::class, AdministrativeNeedPolicy::class);
        Gate::policy(FaultReport::class, FaultReportPolicy::class);
        Gate::policy(RequestAttachment::class, RequestAttachmentPolicy::class);

        Event::listen(EmployeeTerminated::class, [CancelNeedsOnTermination::class, 'handle']);
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
