<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\EmployeeTerminationRequest;

/** @mixin EmployeeTerminationRequest */
final class TerminationRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var EmployeeTerminationRequest $termination */
        $termination = $this->resource;

        return [
            'id' => $termination->id,
            'employee' => [
                'id' => $termination->employee->id,
                'employee_number' => $termination->employee->employee_number,
                'name' => $termination->employee->translatedName(),
            ],
            'terminated_at' => $termination->terminated_at->toDateString(),
            'termination_reason' => $termination->termination_reason,
            /** pending | approved | rejected | cancelled */
            'status' => $termination->status->value,
            'requested_by' => ['id' => $termination->requestedBy->id, 'name' => $termination->requestedBy->name],
            'decided_by_user_id' => $termination->decided_by_user_id,
            'decided_at' => $termination->decided_at?->toIso8601String(),
            'decision_note' => $termination->decision_note,
            'created_at' => $termination->created_at?->toIso8601String(),
        ];
    }
}
