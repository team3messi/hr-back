<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Complaints\Actions\AccessLog\ListComplaintAccessLog;
use Modules\Complaints\Actions\AccessLog\ListComplaintAccessLogOversight;
use Modules\Complaints\Actions\AccessLog\ResolveAccessLogMasking;
use Modules\Complaints\Http\Requests\ComplaintAccessLogIndexRequest;
use Modules\Complaints\Http\Requests\ComplaintAccessLogShowRequest;
use Modules\Complaints\Http\Resources\ComplaintAccessLogResource;
use Modules\Identity\Models\User;

/**
 * @tags Complaint access log
 */
final class ComplaintAccessLogController
{
    /**
     * A complaint's access log.
     *
     * Every authorized read and action on the complaint (metadata only), newest first. The complaint's current
     * handlers only; anyone else gets 404 (the Deputy CEO's oversight uses `GET complaint-access-logs`). The read is
     * itself logged.
     */
    public function show(ComplaintAccessLogShowRequest $request, ListComplaintAccessLog $action, ResolveAccessLogMasking $masking): AnonymousResourceCollection
    {
        $entries = $action->handle($request->complaint(), $request->viewer(), $request->perPage());
        ComplaintAccessLogResource::shareMasks($masking->handle($request->viewer(), $entries->items()));

        return ComplaintAccessLogResource::collection($entries);
    }

    /**
     * All complaint access entries (Deputy CEO oversight).
     *
     * Deputy CEO only (V15). Metadata only (who, when, what), newest first, optionally for one complaint (`complaint_ref`; no per-user filter);
     * never complaints where the Deputy CEO is accused. The complainant and disclosed people are masked on complaints
     * the Deputy CEO doesn't handle (CP1).
     */
    public function index(ComplaintAccessLogIndexRequest $request, ListComplaintAccessLogOversight $action, ResolveAccessLogMasking $masking): AnonymousResourceCollection
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 401);

        $entries = $action->handle($viewer, $request->filter('complaint_ref'), $request->perPage());
        ComplaintAccessLogResource::shareMasks($masking->handle($viewer, $entries->items()));

        return ComplaintAccessLogResource::collection($entries);
    }
}
