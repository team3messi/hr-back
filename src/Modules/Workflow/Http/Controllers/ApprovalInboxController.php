<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Workflow\Actions\ListApprovalInbox;
use Modules\Workflow\Http\Requests\ListApprovalInboxRequest;
use Modules\Workflow\Http\Resources\InboxItemResource;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Approvals
 */
final class ApprovalInboxController extends Controller
{
    /**
     * Pending my action.
     *
     * Steps I can approve or reject now: assigned to me (department manager), assigned to a manager who
     * delegated to me today, or waiting for one of my roles (e.g. HR). Never my own requests, nor requests
     * where I approved an earlier step. Oldest first; paginated.
     *
     * @throws AccessDeniedHttpException 403 `password_change_required` / `account_disabled` (the account must set a new password first, or was disabled)
     */
    public function index(ListApprovalInboxRequest $request, ListApprovalInbox $action): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return InboxItemResource::collection($action->handle($user, $request->requestType(), $request->perPage(), $request->approverKind()));
    }
}
