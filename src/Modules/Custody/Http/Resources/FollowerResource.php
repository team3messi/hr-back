<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin DepartmentCustodyFollower */
final class FollowerResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['department', 'appointedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'department_id' => $this->department_id,
            /** Summary (display fields only; null when you may not open it). */
            'department' => Summaries::department($this->resource->department),
            'employee' => $this->whenLoaded('employee', fn (): array => ['id' => $this->employee->id, 'name' => $this->employee->translatedName()]),
            'appointed_by_user_id' => $this->appointed_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'appointed_by' => Summaries::user($this->resource->appointedBy, self::viewerOf($request)),
            'appointed_at' => $this->appointed_at->toIso8601String(),
        ];
    }
}
