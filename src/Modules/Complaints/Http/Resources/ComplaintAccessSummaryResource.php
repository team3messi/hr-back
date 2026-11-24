<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * B1-4: one complaint of the Deputy CEO's oversight, by its opaque reference only.
 *
 * @property array{complaint_ref: string, entry_count: int, last_access_at: string} $resource
 */
final class ComplaintAccessSummaryResource extends JsonResource
{
    /** @return array{complaint_ref: string, entry_count: int, last_access_at: string} */
    public function toArray(Request $request): array
    {
        return [
            /** The same opaque reference as in GET complaint-access-logs (filter it with `complaint_ref`). */
            'complaint_ref' => $this->resource['complaint_ref'],
            /**
             * How many entries the oversight list shows for it.
             *
             * @var int
             */
            'entry_count' => $this->resource['entry_count'],
            /** When the newest of those entries happened (ISO 8601). */
            'last_access_at' => $this->resource['last_access_at'],
        ];
    }
}
