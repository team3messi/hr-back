<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Models\ComplaintDelegation;

/** @mixin ComplaintDelegation */
final class ComplaintDelegationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $today = now()->toDateString();

        return [
            'id' => $this->id,
            /** ceo | owner */
            'channel' => $this->channel,
            'delegator' => ['id' => $this->delegator->id, 'name' => $this->delegator->name],
            'delegate' => ['id' => $this->delegate->id, 'name' => $this->delegate->name],
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'reason' => $this->reason,
            'is_active' => $this->revoked_at === null && $this->starts_on->toDateString() <= $today && $this->ends_on->toDateString() >= $today,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
        ];
    }
}
