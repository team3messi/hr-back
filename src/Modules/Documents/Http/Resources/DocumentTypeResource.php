<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Documents\Models\DocumentType;

/** @mixin DocumentType */
final class DocumentTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Name in the request locale (falls back to Arabic). */
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'visible_to_manager' => $this->visible_to_manager,
            'is_financial' => $this->is_financial,
            'has_expiry' => $this->has_expiry,
            'is_active' => $this->is_active,
            /** A system type (it has a code): produced by the application only, never uploaded by hand (#14). */
            'is_system' => $this->code !== null,
        ];
    }
}
