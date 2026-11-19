<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Actions\ListComplaintDelegations;
use Modules\Complaints\Actions\RevokeComplaintDelegation;
use Modules\Complaints\Http\Requests\ListComplaintDelegationsRequest;
use Modules\Complaints\Http\Requests\StoreComplaintDelegationRequest;
use Modules\Complaints\Http\Resources\ComplaintDelegationResource;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Recorded delegations of the CEO channel (very confidential complaints, §13.2-4) and of the owner channel
 * (complaints against the CEO, §13.2-8). Created and revoked only by the CEO / owner personally.
 *
 * @tags Complaints: delegations
 */
final class ComplaintDelegationController extends Controller
{
    /**
     * List my complaint delegations.
     *
     * Those I gave (as CEO or owner) or received. Nobody else ever sees them.
     */
    public function index(ListComplaintDelegationsRequest $request, ListComplaintDelegations $action): AnonymousResourceCollection
    {
        return ComplaintDelegationResource::collection($action->handle($this->user($request), $request->perPage()));
    }

    /**
     * Record a complaint delegation.
     *
     * A CEO (channel `ceo`) or an owner (channel `owner`) lets one active user handle that channel's complaints
     * between two dates (from today). The delegate never sees complaints where they are a party. One at a time.
     *
     * @status 201
     */
    public function store(StoreComplaintDelegationRequest $request, CreateComplaintDelegation $action): ComplaintDelegationResource
    {
        return new ComplaintDelegationResource($action->handle(
            $this->user($request),
            $request->channel(),
            User::query()->findOrFail($request->string('delegate_user_id')->toString()),
            $request->startsOn(),
            $request->endsOn(),
            $request->filled('reason') ? $request->string('reason')->toString() : null,
        ));
    }

    /**
     * Revoke a complaint delegation.
     *
     * Only by the CEO / owner who recorded it. The delegate loses access at once.
     */
    public function revoke(Request $request, string $delegation, RevokeComplaintDelegation $action): ComplaintDelegationResource
    {
        $user = $this->user($request);
        $record = ComplaintDelegation::query()->find($delegation);

        // Someone else's delegation is a 404: its existence is not theirs to know.
        if ($record === null || ($record->delegator_user_id !== $user->id && $record->delegate_user_id !== $user->id)) {
            throw new NotFoundHttpException;
        }

        return new ComplaintDelegationResource($action->handle($record, $user));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
