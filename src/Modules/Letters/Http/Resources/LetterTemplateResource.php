<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Letters\Models\LetterTemplate;

/** @mixin LetterTemplate */
final class LetterTemplateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** thank_you | warning_note | warning | final_warning | contract_renewal | contract_non_renewal */
            'kind' => $this->kind->value,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'body_ar' => $this->body_ar,
            'body_en' => $this->body_en,
            /** @var list<string> The {{placeholders}} this kind may use. */
            'placeholders' => $this->kind->placeholders(),
            'is_active' => $this->is_active,
            'updated_by_user_id' => $this->updated_by_user_id,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
