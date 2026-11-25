<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Workflow\Actions\ListApprovalInbox;
use Modules\Workflow\Http\Requests\ListApprovalInboxRequest;
use Modules\Workflow\Http\Resources\InboxItemResource;
use Modules\Workflow\Services\StepFacts;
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
     * @throws AccessDeniedHttpException 403 `account_disabled` (the account was disabled)
     */
    public function index(ListApprovalInboxRequest $request, ListApprovalInbox $action): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $page = $action->handle($user, $request->requestTypes(), $request->perPage(), $request->approverKind());
        $facts = StepFacts::forPage(collect($page->items()), $user);
        $rows = InboxItemResource::collection($page);

        foreach ($rows->collection ?? [] as $row) {
            if ($row instanceof InboxItemResource) {
                $row->facts = $facts;
            }
        }

        return $rows->additional(['meta' => [
            /** Per request type, over my whole inbox (all pages, without the `request_type` / `type` filter): badges. */
            'counts_by_type' => $action->countsByType($user, $request->approverKind()),
        ]]);
    }
}
