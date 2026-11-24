<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Workflow\Actions\CreateDelegation;
use Modules\Workflow\Actions\ListDelegations;
use Modules\Workflow\Actions\RevokeDelegation;
use Modules\Workflow\Http\Requests\ListDelegationsRequest;
use Modules\Workflow\Http\Requests\StoreDelegationRequest;
use Modules\Workflow\Http\Resources\DelegationResource;
use Modules\Workflow\Models\Delegation;

/**
 * @tags Delegations
 */
final class DelegationController extends Controller
{
    /**
     * List delegations.
     *
     * HR (`delegations.manage`) sees all; others see the delegations where they are the delegator or the delegate.
     * Revoked ones are hidden unless `include_revoked=1`. Newest first; paginated.
     */
    public function index(ListDelegationsRequest $request, ListDelegations $action): AnonymousResourceCollection
    {
        return DelegationResource::collection($action->handle($this->user($request), $request->filters(), $request->perPage()));
    }

    /**
     * Create a delegation.
     *
     * A department manager lets one active employee approve their steps between two dates (from today on);
     * the delegate acts "on behalf of" the manager, who can still act. HR (`delegations.manage`) can create one
     * for any manager (e.g. an absent one). One delegation per manager at a time (no overlapping dates).
     *
     * @throws ValidationException 422 when the delegator manages no department or already has a delegation in those dates
     */
    public function store(StoreDelegationRequest $request, CreateDelegation $action): DelegationResource
    {
        $delegator = $request->delegator();
        abort_if($delegator === null, 403);

        /** @status 201 */
        return new DelegationResource($action->handle(
            $this->user($request),
            $delegator,
            $request->delegate(),
            $request->startsOn(),
            $request->endsOn(),
            $request->filled('reason') ? $request->string('reason')->toString() : null,
        ));
    }

    /**
     * Revoke a delegation.
     *
     * By the delegator or HR (`delegations.manage`). Not possible once revoked or after its last day.
     *
     * @throws ValidationException 422 when already revoked or ended
     */
    public function revoke(Request $request, Delegation $delegation, RevokeDelegation $action): DelegationResource
    {
        Gate::authorize('revoke', $delegation);

        return new DelegationResource($action->handle($delegation, $this->user($request)));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
