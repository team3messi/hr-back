<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Models\Delegation;

/**
 * @mixin Delegation
 */
final class DelegationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'delegator' => new EmployeeSummaryResource($this->delegator),
            'delegate' => new EmployeeSummaryResource($this->delegate),
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'reason' => $this->reason,
            /** In force today (not revoked, today within the dates). */
            'is_active' => $this->isActiveOn(now()),
            'created_by' => $this->createdBy === null ? null : ['id' => $this->createdBy->id, 'name' => $this->createdBy->name],
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revoked_by' => $this->revokedBy === null ? null : ['id' => $this->revokedBy->id, 'name' => $this->revokedBy->name],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
