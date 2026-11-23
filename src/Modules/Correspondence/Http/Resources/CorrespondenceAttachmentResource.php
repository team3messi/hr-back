<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Correspondence\Models\CorrespondenceAttachment;

/** @mixin CorrespondenceAttachment */
final class CorrespondenceAttachmentResource extends JsonResource
{
    /** @return array{id: string, original_name: string, mime: string, size: int, created_at: string|null} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            /** Bytes. */
            'size' => $this->size,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
