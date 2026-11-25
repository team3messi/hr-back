<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Workflow\Actions\ListPendingApprovals;
use Modules\Workflow\Http\Requests\ListPendingApprovalsRequest;
use Modules\Workflow\Http\Resources\PendingApprovalResource;

/**
 * @tags Workflow
 */
final class PendingApprovalController
{
    /**
     * Pending approvals (oversight).
     *
     * The pending approval steps of the requests you oversee: a department head those of its managed subtree's
     * employees, `requests.view_all` (HR) all; never your own requests. `overdue=1` keeps the steps past their
     * deadline. Oldest deadline first, paginated (`meta.total`). Others 403.
     */
    public function index(ListPendingApprovalsRequest $request, ListPendingApprovals $action): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return PendingApprovalResource::collection($action->handle($user, $request->overdueOnly(), $request->perPage(), $request->requestTypes()));
    }
}
