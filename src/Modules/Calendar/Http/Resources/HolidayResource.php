<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Calendar\Models\Holiday;

/** @mixin Holiday */
final class HolidayResource extends JsonResource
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
            /** Y-m-d */
            'starts_on' => $this->starts_on->toDateString(),
            /** Y-m-d */
            'ends_on' => $this->ends_on->toDateString(),
            'repeats_yearly' => $this->repeats_yearly,
        ];
    }
}
