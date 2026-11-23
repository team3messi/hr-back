<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Correspondence\Models\CorrespondenceComment;

/** @mixin CorrespondenceComment */
final class CorrespondenceCommentResource extends JsonResource
{
    /** @return array{id: string, author: array{id: string, name: string}, body: string, created_at: string|null} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'author' => ['id' => $this->author->id, 'name' => $this->author->employee?->translatedName() ?? $this->author->name],
            'body' => $this->body,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
