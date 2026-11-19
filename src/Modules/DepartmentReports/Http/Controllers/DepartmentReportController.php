<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\DepartmentReports\Actions\ListDepartmentReports;
use Modules\DepartmentReports\Actions\ListPerformanceCycles;
use Modules\DepartmentReports\Actions\RefreshDepartmentReport;
use Modules\DepartmentReports\Actions\SaveDepartmentReportNotes;
use Modules\DepartmentReports\Actions\ShowCycleStatus;
use Modules\DepartmentReports\Actions\SubmitDepartmentReport;
use Modules\DepartmentReports\Http\Requests\ListReportsRequest;
use Modules\DepartmentReports\Http\Requests\MonitorRequest;
use Modules\DepartmentReports\Http\Requests\UpdateReportRequest;
use Modules\DepartmentReports\Http\Resources\DepartmentCycleResource;
use Modules\DepartmentReports\Http\Resources\DepartmentReportResource;
use Modules\DepartmentReports\Http\Resources\PerformanceCycleResource;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Models\User;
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
     * `department_reports.view_all` (administration, hr) sees all; managers their departments (subtree). Filters:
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
     * The department's manager: compiled one last time, then frozen and sent to Administration. The department's
     * cycle is complete once its evaluations are done too (M1).
     */
    public function submit(UpdateReportRequest $request, DepartmentReport $report, SubmitDepartmentReport $action): DepartmentReportResource
    {
        return new DepartmentReportResource($action->handle($report, $this->user($request), $request->notes())->load(['department', 'cycle']));
    }

    /**
     * List performance cycles.
     *
     * `performance.monitor` (administration, hr, auditor). Newest first.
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
     * @response array{data: array<string, mixed>, departments: list<array<string, mixed>>}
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
