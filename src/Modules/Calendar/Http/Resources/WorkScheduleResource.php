<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Models\WorkScheduleDay;
use Modules\Calendar\Models\WorkScheduleVersion;

/** @mixin WorkSchedule */
final class WorkScheduleResource extends JsonResource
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
            'is_active' => $this->is_active,
            /** The hours version in effect today; null when every version starts later. */
            'current_version' => $this->whenLoaded('currentVersion', fn (): ?array => $this->currentVersion === null ? null : self::version($this->currentVersion)),
            /** Every hours version, oldest first (including future ones). */
            'versions' => $this->whenLoaded('versions', fn (): array => $this->versions->map(fn (WorkScheduleVersion $version): array => self::version($version))->values()->all()),
        ];
    }

    /** @return array{id: string, effective_from: string, days: array<int, array{weekday: int, starts_at: string, ends_at: string, crosses_midnight: bool}>} */
    public static function version(WorkScheduleVersion $version): array
    {
        return [
            'id' => $version->id,
            /** Y-m-d: these hours apply from this date until the next version starts. */
            'effective_from' => $version->effective_from->toDateString(),
            /** Hours per weekday (0 = Sunday ... 6 = Saturday); weekdays without hours are absent. */
            'days' => $version->days->map(fn (WorkScheduleDay $day): array => [
                'weekday' => $day->weekday,
                /** HH:MM */
                'starts_at' => substr($day->starts_at, 0, 5),
                /** HH:MM */
                'ends_at' => substr($day->ends_at, 0, 5),
                'crosses_midnight' => $day->crosses_midnight,
            ])->values()->all(),
        ];
    }
}
