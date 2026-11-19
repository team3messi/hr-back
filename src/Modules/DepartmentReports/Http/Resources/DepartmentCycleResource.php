<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\DepartmentReports\Models\DepartmentCycle;

/** @mixin DepartmentCycle */
final class DepartmentCycleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $cycle = $this->resource;

        return [
            'id' => $cycle->id,
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $cycle->department->id, 'code' => $cycle->department->code, 'name' => $cycle->department->name]),
            'manager' => $this->whenLoaded('manager', fn (): ?array => $cycle->manager === null ? null : ['id' => $cycle->manager->id, 'name' => $cycle->manager->translatedName()]),
            'evaluations_total' => $cycle->evaluations_total,
            /** Submitted or excluded. */
            'evaluations_done' => $cycle->evaluations_submitted,
            'report_submitted_at' => $cycle->report_submitted_at?->toIso8601String(),
            /** Both evaluations and report (M1). */
            'completed_at' => $cycle->completed_at?->toIso8601String(),
            /** Flagged at the escalation day; kept even if completed later (M8). */
            'is_late' => $cycle->is_late,
            'late_flagged_at' => $cycle->late_flagged_at?->toIso8601String(),
        ];
    }
}
