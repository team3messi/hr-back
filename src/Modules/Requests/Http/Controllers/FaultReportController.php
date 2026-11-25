<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Requests\Actions\ChangeFaultReportStatus;
use Modules\Requests\Actions\ListFaultReports;
use Modules\Requests\Actions\SubmitFaultReport;
use Modules\Requests\Http\Requests\ChangeFaultReportStatusRequest;
use Modules\Requests\Http\Requests\ListFaultReportsRequest;
use Modules\Requests\Http\Requests\SubmitFaultReportRequest;
use Modules\Requests\Http\Resources\FaultReportResource;
use Modules\Requests\Models\FaultReport;

/**
 * @tags Requests: fault reports
 */
final class FaultReportController
{
    /**
     * List fault reports.
     *
     * Own reports, plus reports recorded for a department the user currently manages (subtree);
     * `fault_reports.manage` (Administration) sees all. Newest first, paginated.
     */
    public function index(ListFaultReportsRequest $request, ListFaultReports $action): AnonymousResourceCollection
    {
        return FaultReportResource::collection($action->handle(
            $this->user($request),
            $request->status(),
            $request->departmentId(),
            $request->mineOnly(),
            $request->perPage(),
        ));
    }

    /**
     * Report a fault or damage.
     *
     * Any user linked to an employee record. No approval chain: it goes straight to Administration
     * (notified). Optional photo (JPG/PNG, max 10 MB): send as multipart/form-data.
     */
    public function store(SubmitFaultReportRequest $request, SubmitFaultReport $action): FaultReportResource
    {
        $user = $this->user($request);

        /** @status 201 */

        return new FaultReportResource($action->handle($user, $user->employee()->firstOrFail(), $request->reportData(), $request->photo()));
    }

    /**
     * Show a fault report with its status history.
     *
     * The reporter, the current manager(s) of the recorded department, or `fault_reports.manage`.
     */
    public function show(FaultReport $faultReport): FaultReportResource
    {
        // M-1 / A.18: hidden → 404, never a 403 that confirms it exists.
        abort_unless(Gate::allows('view', $faultReport), 404);

        return new FaultReportResource($faultReport->load(['reporter', 'department', 'handledBy', 'attachments', 'statusChanges.changedBy']));
    }

    /**
     * Change the status of a fault report.
     *
     * Requires `fault_reports.manage`. Allowed: open → in_progress; open or in_progress → resolved or
     * closed_not_fault (final: cannot be reopened). A note is required for closed_not_fault. The reporter is notified.
     */
    public function changeStatus(ChangeFaultReportStatusRequest $request, FaultReport $faultReport, ChangeFaultReportStatus $action): FaultReportResource
    {
        return new FaultReportResource($action->handle($faultReport, $request->newStatus(), $request->note(), $this->user($request)));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
