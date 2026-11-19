<?php

use App\Providers\AppServiceProvider;
use Modules\Attendance\Providers\AttendanceServiceProvider;
use Modules\Calendar\Providers\CalendarServiceProvider;
use Modules\Complaints\Providers\ComplaintsServiceProvider;
use Modules\Custody\Providers\CustodyServiceProvider;
use Modules\Documents\Providers\DocumentsServiceProvider;
use Modules\Employees\Providers\EmployeesServiceProvider;
use Modules\Identity\Providers\IdentityServiceProvider;
use Modules\Leave\Providers\LeaveServiceProvider;
use Modules\Notifications\Providers\NotificationsServiceProvider;
use Modules\Organization\Providers\OrganizationServiceProvider;
use Modules\Requests\Providers\RequestsServiceProvider;
use Modules\Shared\Providers\SharedServiceProvider;
use Modules\Store\Providers\StoreServiceProvider;
use Modules\Workflow\Providers\WorkflowServiceProvider;

return [
    AppServiceProvider::class,

    // Modules (src/Modules/<Module>/Providers): routes, policies, events.
    SharedServiceProvider::class,
    IdentityServiceProvider::class,
    OrganizationServiceProvider::class,
    EmployeesServiceProvider::class,
    DocumentsServiceProvider::class,
    CalendarServiceProvider::class,
    WorkflowServiceProvider::class,
    LeaveServiceProvider::class,
    RequestsServiceProvider::class,
    NotificationsServiceProvider::class,
    AttendanceServiceProvider::class,
    StoreServiceProvider::class,
    CustodyServiceProvider::class,
    ComplaintsServiceProvider::class,
];
