<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Organization\Models\JobTitle;

/**
 * @mixin JobTitle
 */
final class JobTitleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $jobTitle = $this->resource;

        return [
            'id' => $jobTitle->id,
            /** Name in the request language (falls back to Arabic). */
            'name' => $jobTitle->name,
            'name_ar' => $jobTitle->name_ar,
            'name_en' => $jobTitle->name_en,
            'is_active' => $jobTitle->is_active,
            'created_at' => $jobTitle->created_at?->toIso8601String(),
            'updated_at' => $jobTitle->updated_at?->toIso8601String(),
        ];
    }
}
