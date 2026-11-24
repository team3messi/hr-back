<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Models\ApprovalChain;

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
            'steps' => $this->whenLoaded('steps', fn () => self::steps($this->resource)),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The chain's steps in order (a typed method, so the OpenAPI document gets the item shape).
     *
     * @return list<array{id: string, position: int, approver_kind: ApproverKind, approver_role: string|null, label_ar: string, label_en: string|null, reminder_after_working_days: int|null, escalate_after_working_days: int|null}>
     */
    private static function steps(ApprovalChain $chain): array
    {
        $rows = [];

        foreach ($chain->steps as $step) {
            $rows[] = [
                'id' => $step->id,
                /** @var int */
                'position' => $step->position,
                /** @var 'department_manager'|'role' */
                'approver_kind' => $step->approver_kind,
                /** @var string|null */
                'approver_role' => $step->approver_role,
                'label_ar' => $step->label_ar,
                /** @var string|null */
                'label_en' => $step->label_en,
                /** @var int|null */
                'reminder_after_working_days' => $step->reminder_after_working_days,
                /** @var int|null */
                'escalate_after_working_days' => $step->escalate_after_working_days,
            ];
        }

        return $rows;
    }
}
