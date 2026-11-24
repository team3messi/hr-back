<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Workflow\Actions\ListApprovalDecisions;
use Modules\Workflow\Http\Requests\ListApprovalDecisionsRequest;
use Modules\Workflow\Http\Resources\ApprovalDecisionResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Approvals
 */
final class ApprovalDecisionController
{
    /**
     * Decisions log.
     *
     * The approvals and rejections a user made (including as a delegate), newest first. Default: my own. Another
     * user's (`user_id` or `employee_id`): `requests.view_all` (HR), or a department manager for
     * someone in their subtree. Filters: request type, decision, date range (decision date, inclusive).
     *
     * @throws NotFoundHttpException
     */
    public function index(ListApprovalDecisionsRequest $request, ListApprovalDecisions $action): AnonymousResourceCollection
    {
        return ApprovalDecisionResource::collection($action->handle(
            $request->viewer(),
            $request->decider(),
            $request->requestType(),
            $request->decision(),
            $request->day('from'),
            $request->day('to'),
            $request->perPage(),
        ));
    }
}
