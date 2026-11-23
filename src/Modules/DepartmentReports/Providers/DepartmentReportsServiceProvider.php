<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\DepartmentReports\Console\EscalateCommand;
use Modules\DepartmentReports\Console\MonthEndAlertCommand;
use Modules\DepartmentReports\Console\OpenCycleCommand;
use Modules\DepartmentReports\Console\RemindCommand;
use Modules\DepartmentReports\Console\YearEndSummaryCommand;
use Modules\DepartmentReports\Events\DepartmentReportSubmitted;
use Modules\DepartmentReports\Listeners\RecomputeCompletion;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\DepartmentReports\Policies\DepartmentReportPolicy;
use Modules\DepartmentReports\Sections\AttendanceSection;
use Modules\DepartmentReports\Sections\CircularsSection;
use Modules\DepartmentReports\Sections\CustodySection;
use Modules\DepartmentReports\Sections\EvaluationsSection;
use Modules\DepartmentReports\Sections\LeaveSection;
use Modules\DepartmentReports\Sections\PendingRequestsSection;
use Modules\DepartmentReports\Services\ReportCompiler;
use Modules\Notifications\Listeners\SendPerformanceNotifications;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Shared\Providers\ModuleServiceProvider;

final class DepartmentReportsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        // Report order. The Circulars module only binds AcknowledgmentStats: CircularsSection reads it when bound.
        $this->app->tag([
            AttendanceSection::class,
            LeaveSection::class,
            PendingRequestsSection::class,
            EvaluationsSection::class,
            CustodySection::class,
            CircularsSection::class,
        ], ReportCompiler::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        Gate::policy(DepartmentReport::class, DepartmentReportPolicy::class);
        Gate::define(DepartmentReportPolicy::MONITOR, [DepartmentReportPolicy::class, 'monitor']);

        Event::listen(EvaluationSubmitted::class, [RecomputeCompletion::class, 'handle']);
        Event::listen(EvaluationReopened::class, [RecomputeCompletion::class, 'handle']);
        // The notification listener lives in Notifications; wired here (this module owns the event).
        Event::listen(DepartmentReportSubmitted::class, [SendPerformanceNotifications::class, 'reportSubmitted']);

        if ($this->app->runningInConsole()) {
            $this->commands([
                MonthEndAlertCommand::class,
                OpenCycleCommand::class,
                RemindCommand::class,
                EscalateCommand::class,
                YearEndSummaryCommand::class,
            ]);
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
