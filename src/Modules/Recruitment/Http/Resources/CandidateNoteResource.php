<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Recruitment\Models\CandidateNote;

/** @mixin CandidateNote */
final class CandidateNoteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** @var 'interview'|'general' */
            'kind' => $this->kind->value,
            'body' => $this->body,
            'author' => $this->whenLoaded('author', fn (): array => ['id' => $this->author->id, 'name' => $this->author->employee?->translatedName() ?? $this->author->name]),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
