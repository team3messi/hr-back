<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Requests\Actions\ListRequestsFeed;
use Modules\Requests\Http\Requests\RequestsFeedRequest;
use Modules\Requests\Http\Resources\FeedRowResource;

/** @tags Requests */
final class RequestsFeedController
{
    /**
     * The unified requests feed (F2).
     *
     * One newest-first list (cursor pagination: `meta.next_cursor`) of leave, administrative needs, fingerprint
     * corrections, item requests, memos and fault reports. `scope=mine`: your own requests. `scope=team`: requests
     * of the departments you manage (never your own), or of everyone for a type whose view-all permission you hold;
     * for the CEO and the Deputy CEO only the departments they head, never the company-wide part (M-9). `scope=awaiting_me`: requests
     * with an approval step you may decide now (as `approvals/inbox`, delegations included; never your own). Every row
     * also passes its type's own visibility rule. Filters (`type`, `status`, `from`, `to`, `employee_id`) only narrow
     * the scope. A restricted leave type you may not see reads `{id: null, code: null, name: "Leave"}` (H-17).
     * `abilities` per row: `decide` (an approval step awaits you: decide it via `approvals/inbox`), `withdraw`,
     * `cancel` (the same flags as the type's own resource). No totals are returned. No employee record: empty.
     */
    public function index(RequestsFeedRequest $request, ListRequestsFeed $action): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return FeedRowResource::collection($action->handle($user, $request->scope(), $request->filters(), $request->integer('per_page', 20), $request));
    }
}
