<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Workflow\Actions\ListApprovalChains;
use Modules\Workflow\Actions\SyncApprovalChainSteps;
use Modules\Workflow\Actions\UpdateApprovalChain;
use Modules\Workflow\Http\Requests\ListApprovalChainsRequest;
use Modules\Workflow\Http\Requests\SyncApprovalChainStepsRequest;
use Modules\Workflow\Http\Requests\UpdateApprovalChainRequest;
use Modules\Workflow\Http\Resources\ApprovalChainResource;
use Modules\Workflow\Models\ApprovalChain;

/**
 * @tags Approval chains
 */
final class ApprovalChainController extends Controller
{
    /**
     * List approval chains.
     *
     * One chain per request type, with its steps. Requires `approval_chains.manage` (Administration).
     */
    public function index(ListApprovalChainsRequest $request, ListApprovalChains $action): AnonymousResourceCollection
    {
        return ApprovalChainResource::collection($action->handle($request->perPage()));
    }

    /**
     * Show an approval chain.
     *
     * Requires `approval_chains.manage`.
     */
    public function show(ApprovalChain $approvalChain): ApprovalChainResource
    {
        Gate::authorize('view', $approvalChain);

        return new ApprovalChainResource($approvalChain->load('steps'));
    }

    /**
     * Update an approval chain.
     *
     * Rename or (de)activate. While inactive, requests of its type cannot be submitted (422). Audited.
     * Requires `approval_chains.manage`.
     */
    public function update(UpdateApprovalChainRequest $request, ApprovalChain $approvalChain, UpdateApprovalChain $action): ApprovalChainResource
    {
        return new ApprovalChainResource($action->handle($approvalChain, $request->changes()));
    }

    /**
     * Replace the steps of an approval chain.
     *
     * The steps in order. `department_manager` steps go to the requester's department manager (up the tree when
     * needed); `role` steps go to the users with that role. Only department_manager steps may escalate.
     * Applies to NEW requests only; submitted requests keep their steps. Audited. Requires `approval_chains.manage`.
     */
    public function syncSteps(SyncApprovalChainStepsRequest $request, ApprovalChain $approvalChain, SyncApprovalChainSteps $action): ApprovalChainResource
    {
        return new ApprovalChainResource($action->handle($approvalChain, $request->steps()));
    }
}
