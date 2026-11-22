<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Deputy CEO's monthly counts. `count` is null and `display` is "<3" when the number is 1 or 2.
 *
 * @property array{year: int, month: int, confidential: array{count: int|null, display: string}, overdue: array{count: int|null, display: string}} $resource
 */
final class ComplaintStatsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** @var int */
            'year' => $this->resource['year'],
            /** @var int */
            'month' => $this->resource['month'],
            /**
             * Confidential + very confidential complaints filed in the month (combined).
             *
             * @var array{count: int|null, display: string}
             */
            'confidential' => $this->resource['confidential'],
            /**
             * Complaints (every level but complaints against the CEO) whose deadline passed in the month without closing.
             *
             * @var array{count: int|null, display: string}
             */
            'overdue' => $this->resource['overdue'],
        ];
    }
}
