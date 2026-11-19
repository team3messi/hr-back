<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * All system settings (stored values, or defaults when never changed).
 *
 * @property array<string, mixed> $resource
 */
final class SettingsResource extends JsonResource
{
    /** @return array{weekend_days: list<int>} */
    public function toArray(Request $request): array
    {
        /** @var list<int> $weekendDays */
        $weekendDays = $this->resource['weekend_days'];

        return [
            /** Weekend days (0 = Sunday … 5 = Friday, 6 = Saturday). */
            'weekend_days' => $weekendDays,
        ];
    }
}
