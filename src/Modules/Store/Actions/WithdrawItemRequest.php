<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/** Withdraws a PENDING request through the engine (pending-only, under the instance lock). */
final readonly class WithdrawItemRequest
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(ItemRequest $request, User $user, ?string $reason): ItemRequest
    {
        $instance = $request->approvalInstance;

        if ($request->status !== ItemRequestStatus::Pending || ! $instance instanceof ApprovalInstance) {
            throw ValidationException::withMessages(['item_request' => __('store.request_not_pending')]);
        }

        $this->engine->withdraw($instance, $user, $reason);

        return $request->refresh()->load(ShowItemRequest::RELATIONS);
    }
}
