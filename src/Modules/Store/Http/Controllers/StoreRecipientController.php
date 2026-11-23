<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Store\Actions\ListStoreRecipients;
use Modules\Store\Http\Requests\StoreRecipientsRequest;
use Modules\Store\Http\Resources\StoreRecipientResource;

/**
 * @tags Store
 */
final class StoreRecipientController
{
    /**
     * Handover recipients (picker).
     *
     * V25: `store.handover` or `custody.manage` (the storekeeper); others 403. ACTIVE employees only, never yourself;
     * `search` matches the name or the employee number; at most 50 rows, ordered by name; no pagination. Throttled
     * (60 / minute).
     */
    public function index(StoreRecipientsRequest $request, ListStoreRecipients $action): AnonymousResourceCollection
    {
        return StoreRecipientResource::collection($action->handle($request->viewer(), $request->search()));
    }
}
