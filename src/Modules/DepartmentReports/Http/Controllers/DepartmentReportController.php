<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\DepartmentReports\Actions\BuildPeriodReport;
use Modules\DepartmentReports\Actions\ListDepartmentReports;
use Modules\DepartmentReports\Actions\ListPerformanceCycles;
use Modules\DepartmentReports\Actions\RefreshDepartmentReport;
use Modules\DepartmentReports\Actions\SaveDepartmentReportNotes;
use Modules\DepartmentReports\Actions\ShowCycleStatus;
use Modules\DepartmentReports\Actions\SubmitDepartmentReport;
use Modules\DepartmentReports\Http\Requests\ListReportsRequest;
use Modules\DepartmentReports\Http\Requests\MonitorRequest;
use Modules\DepartmentReports\Http\Requests\PeriodReportRequest;
use Modules\DepartmentReports\Http\Requests\UpdateReportRequest;
use Modules\DepartmentReports\Http\Resources\DepartmentCycleResource;
use Modules\DepartmentReports\Http\Resources\DepartmentReportResource;
use Modules\DepartmentReports\Http\Resources\PerformanceCycleResource;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Performance\Models\PerformanceCycle;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Department reports
 */
final class DepartmentReportController
{
    /**
     * List department reports.
     *
     * `department_reports.view_all` (hr) sees all; managers their departments (subtree). Filters:
     * cycle, department, status. Newest cycle first.
     */
    public function index(ListReportsRequest $request, ListDepartmentReports $action): AnonymousResourceCollection
    {
        return DepartmentReportResource::collection($action->handle(
            $this->user($request),
            $request->optional('cycle_id'),
            $request->optional('department_id'),
            $request->optional('status'),
            $request->perPage(),
        ));
    }

    /**
     * A period report (V57).
     *
     * One employee (`employee_id`) or one team (`department_id`, with its sub-departments) between `from` and `to`
     * (Y-m-d, at most 366 days): a week, a month or any days. Compiled now from the data already in the system;
     * nobody writes it. Per employee: attendance totals, approved leave days, issued thank-you letters, and warnings
     * (only for the warnings staff, `includes_warnings`). `department_reports.view_all` reads anyone; department
     * managers their departments' subtree (anything else answers like an unknown id). Export it with the
     * `report_period` export.
     *
     * @response array{data: array{from: string, to: string, days: int, subject: array{type: string, id: string, name: string|null, employee_number: string|null}, includes_warnings: bool, employees: list<array{employee_id: string, employee_number: string|null, name: string|null, department: string|null, present_days: int, incomplete_days: int, unexcused_absent_days: int, excused_absent_days: int, on_leave_days: int, late_days: int, late_minutes: int, early_leave_days: int, early_leave_minutes: int, overtime_minutes: int, worked_minutes: int, leave_days: float, thank_you_letters: int, warnings?: int}>, totals: array<string, float|int>}}
     */
    public function period(PeriodReportRequest $request, BuildPeriodReport $action): JsonResponse
    {
        return new JsonResponse(['data' => $action->handle($this->user($request), $request->subject(), $request->from(), $request->to())]);
    }

    /**
     * Teams for a period report (V57).
     *
     * The departments the reader may report on, by name: every active department for
     * `department_reports.view_all`, the managed subtree for a department manager; 403 for anyone else.
     *
     * @response array{data: list<array{id: string, name: string, parent_id: string|null}>}
     */
    public function periodTeams(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $all = $user->can(Permission::DepartmentReportsViewAll->value);
        $managed = $all ? [] : ($user->employee?->managedDepartmentSubtreeIds() ?? []);

        if (! $all && $managed === []) {
            throw new AccessDeniedHttpException;
        }

        $teams = Department::query()
            ->where('is_active', true)
            ->when(! $all, fn ($q) => $q->whereIn('id', $managed))
            ->orderBy('name_ar')
            ->get()
            ->map(fn (Department $d): array => ['id' => $d->id, 'name' => $d->name, 'parent_id' => $d->parent_id])
            ->values()
            ->all();

        return new JsonResponse(['data' => $teams]);
    }

    /**
     * Show a department report.
     *
     * Same visibility as the list. The compiled sections are a snapshot (refresh to update a draft).
     */
    public function show(DepartmentReport $report): DepartmentReportResource
    {
        Gate::authorize('view', $report);

        return new DepartmentReportResource($report->load(['department', 'cycle']));
    }

    /**
     * Refresh a draft report.
     *
     * The department's manager: recompiles every section from current data.
     */
    public function refresh(UpdateReportRequest $request, DepartmentReport $report, RefreshDepartmentReport $action): DepartmentReportResource
    {
        return new DepartmentReportResource($action->handle($report)->load(['department', 'cycle']));
    }

    /**
     * Save the manager's notes.
     *
     * The department's manager, while the report is a draft.
     */
    public function update(UpdateReportRequest $request, DepartmentReport $report, SaveDepartmentReportNotes $action): DepartmentReportResource
    {
        return new DepartmentReportResource($action->handle($report, $request->notes())->load(['department', 'cycle']));
    }

    /**
     * Submit the report.
     *
     * The department's manager: compiled one last time, then frozen and sent to HR. The department's
     * cycle is complete once its evaluations are done too (M1).
     */
    public function submit(UpdateReportRequest $request, DepartmentReport $report, SubmitDepartmentReport $action): DepartmentReportResource
    {
        return new DepartmentReportResource($action->handle($report, $this->user($request), $request->notes())->load(['department', 'cycle']));
    }

    /**
     * List performance cycles.
     *
     * `performance.monitor` (hr, deputy_ceo). Newest first.
     */
    public function cycles(MonitorRequest $request, ListPerformanceCycles $action): AnonymousResourceCollection
    {
        return PerformanceCycleResource::collection($action->handle($request->perPage()));
    }

    /**
     * A cycle's department status.
     *
     * `performance.monitor`: per department, evaluations done / total, the report, completion and the Late flag
     * (the review report).
     *
     * @response array{data: PerformanceCycleResource, departments: list<DepartmentCycleResource>}
     */
    public function cycle(MonitorRequest $request, PerformanceCycle $cycle, ShowCycleStatus $action): JsonResponse
    {
        return (new PerformanceCycleResource($cycle))->additional([
            'departments' => DepartmentCycleResource::collection($action->handle($cycle)),
        ])->response();
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
