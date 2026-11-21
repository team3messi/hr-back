<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\ScheduleOverrideTarget;

/** @mixin ScheduleOverride */
final class ScheduleOverrideResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Name in the request locale (falls back to Arabic). */
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'work_schedule_id' => $this->work_schedule_id,
            'work_schedule' => $this->whenLoaded('schedule', fn (): array => ['id' => $this->schedule->id, 'name' => $this->schedule->name]),
            /** Y-m-d */
            'starts_on' => $this->starts_on->toDateString(),
            /** Y-m-d */
            'ends_on' => $this->ends_on->toDateString(),
            'applies_to_everyone' => $this->applies_to_everyone,
            /** H-31 / H-32: pending (an override covering past dates, waiting for a second person: not applied) | approved. */
            'approval_status' => $this->approval_status,
            'requested_by_user_id' => $this->requested_by_user_id,
            'approved_by_user_id' => $this->approved_by_user_id,
            'approved_at' => $this->approved_at?->toIso8601String(),
            /** Targeted departments (each covers its whole subtree). Empty when applies_to_everyone. */
            'departments' => $this->whenLoaded('targets', fn (): array => $this->targets
                ->filter(fn (ScheduleOverrideTarget $target): bool => $target->department !== null)
                ->map(fn (ScheduleOverrideTarget $target): array => ['id' => $target->department?->id, 'name' => $target->department?->name])
                ->values()->all()),
            /** Targeted employees. Empty when applies_to_everyone. */
            'employees' => $this->whenLoaded('targets', fn (): array => $this->targets
                ->filter(fn (ScheduleOverrideTarget $target): bool => $target->employee !== null)
                ->map(fn (ScheduleOverrideTarget $target): array => [
                    'id' => $target->employee?->id,
                    'employee_number' => $target->employee?->employee_number,
                    'full_name_ar' => $target->employee?->full_name_ar,
                    'full_name_en' => $target->employee?->full_name_en,
                ])
                ->values()->all()),
        ];
    }
}
