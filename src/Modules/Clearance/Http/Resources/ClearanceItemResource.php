<?php

declare(strict_types=1);

namespace Modules\Clearance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Clearance\Models\ClearanceItem;

/**
 * One clearance item (the answer of add / resolve).
 *
 * @mixin ClearanceItem
 */
final class ClearanceItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'clearance_id' => $this->clearance_id,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'subject_id' => $this->subject_id,
            /** pending | done | written_off | not_applicable */
            'status' => $this->status->value,
            'note' => $this->note,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
