<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Leave\Models\EmployeeLeaveEntitlement;

/** @mixin EmployeeLeaveEntitlement */
final class EntitlementOverrideResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'leave_type' => $this->whenLoaded('leaveType', fn (): array => [
                'id' => $this->leaveType->id,
                'code' => $this->leaveType->code,
                'name' => $this->leaveType->name,
                'unit' => $this->leaveType->unit,
            ]),
            /** Days per year, or minutes per month for hourly leave. */
            'amount' => $this->amount,
            'effective_from' => $this->effective_from->toDateString(),
            'reason' => $this->reason,
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
