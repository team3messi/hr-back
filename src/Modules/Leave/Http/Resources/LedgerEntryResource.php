<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Leave\Models\LeaveBalanceEntry;

/** @mixin LeaveBalanceEntry */
final class LedgerEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'leave_type_id' => $this->leave_type_id,
            /** opening | accrual | grant | carry_over | carry_over_forfeit | adjustment | correction_refund */
            'kind' => $this->kind,
            'year' => $this->year,
            'month' => $this->month,
            'amount' => $this->amount,
            'effective_on' => $this->effective_on->toDateString(),
            'reason' => $this->reason,
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
