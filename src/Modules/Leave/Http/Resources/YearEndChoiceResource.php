<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Leave\Models\LeaveYearEndChoice;

/**
 * V53: a year-end payout for HR's list (or the choice the employee just saved).
 *
 * @property LeaveYearEndChoice $resource
 */
final class YearEndChoiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $c = $this->resource;
        $employee = $c->relationLoaded('employee') ? $c->employee : null;

        return [
            'id' => $c->id,
            'year' => $c->year,
            'leave_type' => ['id' => $c->leaveType->id, 'name' => $c->leaveType->name],
            'employee' => $employee === null ? null : [
                'id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'name' => $employee->translatedName(),
                'department' => ['id' => $employee->department->id, 'name' => $employee->department->name],
            ],
            /** `carry_over` | `payout`. */
            'choice' => $c->choice->value,
            /** False when the year closed without a choice (a payout by default). */
            'chosen_by_employee' => $c->chosen_by_user_id !== null,
            'chosen_at' => $c->chosen_at?->toIso8601String(),
            /** The closed year's remaining days; null until the year is closed. */
            'days' => $c->days,
            /** Payouts: `pending` | `approved` | `rejected`; null for a carry-over or before the year closes. */
            'status' => $c->status?->value,
            'decided_at' => $c->decided_at?->toIso8601String(),
            'decision_note' => $c->decision_note,
        ];
    }
}
