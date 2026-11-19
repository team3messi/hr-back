<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{handling: array{open: int, in_progress: int, overdue: int}, mine: array{open: int, closed: int}} $resource
 */
final class ComplaintDashboardResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** Complaints you currently handle. */
            'handling' => $this->resource['handling'],
            /** Your own complaints. */
            'mine' => $this->resource['mine'],
        ];
    }
}
