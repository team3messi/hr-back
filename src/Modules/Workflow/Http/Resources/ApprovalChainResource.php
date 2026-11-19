<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalChainStep;

/**
 * @mixin ApprovalChain
 */
final class ApprovalChainResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'request_type' => $this->request_type,
            'name' => $this->translatedName(),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'is_active' => $this->is_active,
            'steps' => $this->whenLoaded('steps', fn () => $this->steps->map(fn (ApprovalChainStep $step): array => [
                'id' => $step->id,
                'position' => $step->position,
                'approver_kind' => $step->approver_kind,
                'approver_role' => $step->approver_role,
                'label_ar' => $step->label_ar,
                'label_en' => $step->label_en,
                'reminder_after_working_days' => $step->reminder_after_working_days,
                'escalate_after_working_days' => $step->escalate_after_working_days,
            ])->all()),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
