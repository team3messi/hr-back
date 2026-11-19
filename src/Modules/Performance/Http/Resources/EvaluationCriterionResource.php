<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Performance\Models\EvaluationCriterion;

/** @mixin EvaluationCriterion */
final class EvaluationCriterionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->translatedName(),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'position' => $this->position,
            'is_active' => $this->is_active,
        ];
    }
}
