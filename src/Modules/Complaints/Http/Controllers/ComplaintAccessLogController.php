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
     * handlers, or the owner (oversight of all complaints); anyone else gets 404. The read is itself logged.
     * For the owner as an oversight reader (not a handler of this complaint), the complainant and disclosed people
     * appear only as `actor: complainant | disclosed`, without their identity (CP1).
     */
    public function show(ComplaintAccessLogShowRequest $request, ListComplaintAccessLog $action, ResolveAccessLogMasking $masking): AnonymousResourceCollection
    {
        $entries = $action->handle($request->complaint(), $request->viewer(), $request->perPage());
        ComplaintAccessLogResource::shareMasks($masking->handle($request->viewer(), $entries->items()));

        return ComplaintAccessLogResource::collection($entries);
    }

    /**
     * All complaint access entries (owner oversight).
     *
     * Owner only. Metadata only (who, when, what), newest first, optionally for one complaint or one user. The
     * complainant and disclosed people are masked on complaints the owner doesn't handle (CP1).
     */
    public function index(ComplaintAccessLogIndexRequest $request, ListComplaintAccessLogOversight $action, ResolveAccessLogMasking $masking): AnonymousResourceCollection
    {
        $entries = $action->handle($request->filter('complaint_id'), $request->filter('user_id'), $request->perPage());
        $viewer = $request->user();

        if ($viewer instanceof User) {
            ComplaintAccessLogResource::shareMasks($masking->handle($viewer, $entries->items()));
        }

        return ComplaintAccessLogResource::collection($entries);
    }
}
