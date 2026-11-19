<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Workflow\Actions\ApproveApprovalStep;
use Modules\Workflow\Actions\RejectApprovalStep;
use Modules\Workflow\Http\Requests\ApproveStepRequest;
use Modules\Workflow\Http\Requests\RejectStepRequest;
use Modules\Workflow\Http\Resources\ApprovalInstanceResource;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * @tags Approvals
 */
final class ApprovalStepController extends Controller
{
    /**
     * Approve a step.
     *
     * Allowed for the assigned manager, their delegate today (recorded as "on behalf of"), or a user with the
     * step's role. Never the requester, nor someone who approved an earlier step. The next step is activated,
     * or the request becomes approved after the last step. Returns the request's approval with its steps.
     *
     * @throws AuthorizationException 403 when I may not decide this step
     * @throws ValidationException 422 when the step is no longer waiting for a decision
     */
    public function approve(ApproveStepRequest $request, ApprovalInstanceStep $approvalStep, ApproveApprovalStep $action): ApprovalInstanceResource
    {
        return $this->respond($action->handle($approvalStep, $this->user($request), $request->note()));
    }

    /**
     * Reject a step.
     *
     * A reason is required. The request ends (the employee can submit a new one). Same permissions as approve.
     *
     * @throws AuthorizationException 403 when I may not decide this step
     * @throws ValidationException 422 when the step is no longer waiting for a decision
     */
    public function reject(RejectStepRequest $request, ApprovalInstanceStep $approvalStep, RejectApprovalStep $action): ApprovalInstanceResource
    {
        return $this->respond($action->handle($approvalStep, $this->user($request), $request->string('reason')->toString()));
    }

    private function respond(ApprovalInstance $instance): ApprovalInstanceResource
    {
        return new ApprovalInstanceResource($instance->load([
            'requester', 'submitter', 'steps.assignedEmployee', 'steps.decidedBy', 'steps.onBehalfOf', 'events.actor',
        ]));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
