<?php

use App\Providers\AppServiceProvider;
use Modules\Attendance\Providers\AttendanceServiceProvider;
use Modules\Calendar\Providers\CalendarServiceProvider;
use Modules\Circulars\Providers\CircularsServiceProvider;
use Modules\Clearance\Providers\ClearanceServiceProvider;
use Modules\Complaints\Providers\ComplaintsServiceProvider;
use Modules\Contracts\Providers\ContractsServiceProvider;
use Modules\Correspondence\Providers\CorrespondenceServiceProvider;
use Modules\Custody\Providers\CustodyServiceProvider;
use Modules\Dashboard\Providers\DashboardServiceProvider;
use Modules\DepartmentReports\Providers\DepartmentReportsServiceProvider;
use Modules\Documents\Providers\DocumentsServiceProvider;
use Modules\Employees\Providers\EmployeesServiceProvider;
use Modules\Exports\Providers\ExportsServiceProvider;
use Modules\HrImports\Providers\HrImportsServiceProvider;
use Modules\Identity\Providers\IdentityServiceProvider;
use Modules\Leave\Providers\LeaveServiceProvider;
use Modules\Letters\Providers\LettersServiceProvider;
use Modules\Memos\Providers\MemosServiceProvider;
use Modules\Notifications\Providers\NotificationsServiceProvider;
use Modules\Organization\Providers\OrganizationServiceProvider;
use Modules\Performance\Providers\PerformanceServiceProvider;
use Modules\Recruitment\Providers\RecruitmentServiceProvider;
use Modules\Requests\Providers\RequestsServiceProvider;
use Modules\Shared\Providers\SharedServiceProvider;
use Modules\Store\Providers\StoreServiceProvider;
use Modules\Training\Providers\TrainingServiceProvider;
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
    HrImportsServiceProvider::class,
    CustodyServiceProvider::class,
    ComplaintsServiceProvider::class,
    PerformanceServiceProvider::class,
    DepartmentReportsServiceProvider::class,
    LettersServiceProvider::class,
    ContractsServiceProvider::class,
    CircularsServiceProvider::class,
    MemosServiceProvider::class,
    ExportsServiceProvider::class,
    DashboardServiceProvider::class,
    ClearanceServiceProvider::class,
    CorrespondenceServiceProvider::class,
    RecruitmentServiceProvider::class,
    TrainingServiceProvider::class,
];
