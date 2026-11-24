<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Actions\ListComplaintDelegations;
use Modules\Complaints\Actions\RevokeComplaintDelegation;
use Modules\Complaints\Http\Requests\ListComplaintDelegationsRequest;
use Modules\Complaints\Http\Requests\StoreComplaintDelegationRequest;
use Modules\Complaints\Http\Resources\ComplaintDelegationResource;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Recorded delegations of the CEO channel (very confidential complaints, §13.2-4). Created and revoked only by the
 * CEO personally. (Complaints against the CEO go to the Deputy CEO alone and can't be delegated.)
 *
 * @tags Complaints: delegations
 */
final class ComplaintDelegationController extends Controller
{
    /**
     * List my complaint delegations.
     *
     * Those I gave (as CEO) or received. Nobody else ever sees them.
     */
    public function index(ListComplaintDelegationsRequest $request, ListComplaintDelegations $action): AnonymousResourceCollection
    {
        return ComplaintDelegationResource::collection($action->handle($this->user($request), $request->perPage()));
    }

    /**
     * Record a complaint delegation.
     *
     * The CEO (channel `ceo`, the only delegable one) lets one active user handle very confidential complaints
     * between two dates (from today). The delegate never sees complaints where they are a party. One at a time.
     *
     * @status 201
     */
    public function store(StoreComplaintDelegationRequest $request, CreateComplaintDelegation $action): ComplaintDelegationResource
    {
        /** @status 201 */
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
     * Only by the CEO who recorded it. The delegate loses access at once.
     *
     * @throws AccessDeniedHttpException the delegate (only the CEO who recorded it may revoke)
     * @throws ValidationException the delegation is no longer revocable (already revoked or ended)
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
