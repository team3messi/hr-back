<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Performance\Models\PerformanceCycle;

/** @mixin PerformanceCycle */
final class PerformanceCycleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $cycle = $this->resource;

        return [
            'id' => $cycle->id,
            'year' => $cycle->year,
            'month' => $cycle->month,
            'opened_at' => $cycle->opened_at?->toIso8601String(),
            /** Last day to submit (working day N of the next month). */
            'deadline_on' => $cycle->deadline_on->toDateString(),
            /** "Day 4": escalation + Late flag. */
            'escalation_on' => $cycle->escalation_on->toDateString(),
            'month_end_alerted_at' => $cycle->month_end_alerted_at?->toIso8601String(),
            'escalated_at' => $cycle->escalated_at?->toIso8601String(),
        ];
    }
}
