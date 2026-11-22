<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use Illuminate\Support\Facades\Gate;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * F3 (Phase 10): what the viewer may do on an item request NOW: the policy methods the endpoints use plus each action's
 * state rule (WithdrawItemRequest, LowerItemRequestLines, HandoverService::closeRemaining / forRequest). Never depends on
 * a body (M-3). true ⇔ the route answers 2xx with a valid body.
 */
final class ItemRequestAbilities
{
    /** @return array{withdraw: bool, close: bool, lines: bool, handovers: bool} */
    public static function for(?User $viewer, ItemRequest $request): array
    {
        if (! $viewer instanceof User || ! $viewer->is_active) {
            return ['withdraw' => false, 'close' => false, 'lines' => false, 'handovers' => false];
        }

        $gate = Gate::forUser($viewer);
        $pending = $request->status === ItemRequestStatus::Pending;
        $ready = in_array($request->status, [ItemRequestStatus::Approved, ItemRequestStatus::PartiallyHandedOver], true);

        return [
            'withdraw' => $pending && $request->approvalInstance instanceof ApprovalInstance && $gate->allows('withdraw', $request),
            'close' => $ready && $gate->allows('close', $request),
            'lines' => $pending && $gate->allows('lower', $request),
            'handovers' => $ready
                && self::hasRemaining($request)
                && Employee::query()->whereKey($request->employee_id)->where('status', EmployeeStatus::Active)->exists()
                && ! OwnRecordGuard::isOwn($viewer, $request->employee_id) // the requester receives: never to oneself (G-11)
                && $gate->allows('handOver', $request),
        ];
    }

    private static function hasRemaining(ItemRequest $request): bool
    {
        foreach ($request->lines as $line) {
            if (Decimal::cmp($line->remaining(), '0') > 0) {
                return true;
            }
        }

        return false;
    }
}
