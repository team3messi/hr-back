<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * E6 pattern for store requests: when the requester is terminated, their PENDING personal item requests are
 * cancelled through the engine (approvers notified). Approved ones stay as they are, but HandoverService refuses to
 * hand them over (422) while the requester is not active. Shared (department) requests are kept.
 */
final readonly class HandleRequesterTermination
{
    public function __construct(private ApprovalEngine $engine, private AuditLogger $audit, private ClearanceItems $clearance) {}

    public function handle(string $employeeId): void
    {
        $requests = ItemRequest::query()
            ->where('employee_id', $employeeId)
            ->whereNull('for_department_id')
            ->where('status', ItemRequestStatus::Pending)
            ->get();

        foreach ($requests as $request) {
            $instance = $request->approvalInstance;

            if ($instance instanceof ApprovalInstance) {
                DB::transaction(fn () => $this->engine->cancel($instance, null, __('store.cancelled_terminated')));
                $this->clearance->recordDone($employeeId, ClearanceItemKind::ItemRequest, $request); // Q-CL2

                continue;
            }

            // Q-CL2: a pending request without an approval timeline is cancelled too (audited on the request).
            DB::transaction(function () use ($request): void {
                $request->forceFill(['status' => ItemRequestStatus::Cancelled])->save();
                $this->audit->record(AuditAction::Updated, $request, old: ['status' => ItemRequestStatus::Pending->value], new: ['status' => ItemRequestStatus::Cancelled->value], meta: ['operation' => 'item_request_cancelled', 'reason' => __('store.cancelled_terminated')]);
            });
            $this->clearance->recordDone($employeeId, ClearanceItemKind::ItemRequest, $request); // Q-CL2
        }
    }
}
