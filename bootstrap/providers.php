<?php

use App\Providers\AppServiceProvider;
use Modules\Calendar\Providers\CalendarServiceProvider;
use Modules\Documents\Providers\DocumentsServiceProvider;
use Modules\Employees\Providers\EmployeesServiceProvider;
use Modules\Identity\Providers\IdentityServiceProvider;
use Modules\Organization\Providers\OrganizationServiceProvider;
use Modules\Shared\Providers\SharedServiceProvider;

return [
    AppServiceProvider::class,

    // Modules (src/Modules/<Module>/Providers): routes, policies, events.
    SharedServiceProvider::class,
    IdentityServiceProvider::class,
    OrganizationServiceProvider::class,
    EmployeesServiceProvider::class,
    DocumentsServiceProvider::class,
    CalendarServiceProvider::class,
];
