<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use Modules\Complaints\Actions\Stats\ShowComplaintDashboard;
use Modules\Complaints\Actions\Stats\ShowMonthlyComplaintStats;
use Modules\Complaints\Http\Requests\ComplaintDashboardRequest;
use Modules\Complaints\Http\Requests\ComplaintStatsMonthlyRequest;
use Modules\Complaints\Http\Resources\ComplaintDashboardResource;
use Modules\Complaints\Http\Resources\ComplaintStatsResource;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Complaint statistics
 */
final class ComplaintStatsController
{
    /**
     * Monthly complaint counts (Deputy CEO).
     *
     * Deputy CEO only (V4: the former auditor view). Counts only, no names or details: confidential (confidential +
     * very confidential, combined) and overdue (every level but complaints against the CEO). Complaints the Deputy CEO
     * is party to are excluded; 1–2 → "<3".
     */
    public function monthly(ComplaintStatsMonthlyRequest $request, ShowMonthlyComplaintStats $action): ComplaintStatsResource
    {
        return new ComplaintStatsResource($action->handle($this->user($request), $request->integer('year'), $request->integer('month')));
    }

    /**
     * My complaint counters.
     *
     * Any logged-in user: the complaints you currently handle (open / in progress / overdue) and your own
     * complaints (open / closed). Only complaints you may see are counted.
     */
    public function dashboard(ComplaintDashboardRequest $request, ShowComplaintDashboard $action): ComplaintDashboardResource
    {
        return new ComplaintDashboardResource($action->handle($this->user($request)));
    }

    private function user(ComplaintStatsMonthlyRequest|ComplaintDashboardRequest $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
