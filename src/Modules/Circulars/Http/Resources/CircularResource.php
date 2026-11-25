<?php

declare(strict_types=1);

namespace Modules\Circulars\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Circulars\Services\CircularAbilities;
use Modules\Identity\Models\User;
use Modules\Requests\Http\Resources\AttachmentResource;

/** @mixin Circular */
final class CircularResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $mine = $this->relationLoaded('recipients') ? $this->recipients->first() : null;

        return [
            'id' => $this->id,
            /** F3: acknowledge (POST …/acknowledge), withdraw (POST …/withdraw), view_recipients (GET …/recipients): true ⇔ 2xx now. */
            'abilities' => CircularAbilities::for($request->user() instanceof User ? $request->user() : null, $this->resource),
            /** CR-YYYY-NNNN */
            'number' => $this->number,
            /** department | department_heads | all_employees | departments */
            'scope' => $this->scope,
            'department' => $this->whenLoaded('department', fn (): ?array => $this->department === null ? null : ['id' => $this->department->id, 'name' => $this->department->name]),
            'department_ids' => $this->department_ids,
            'requires_acknowledgment' => $this->requires_acknowledgment,
            'title' => $this->title,
            'body' => $this->body,
            /** The author's name in the request language (their employee record's name; the account name without one). */
            'author' => $this->whenLoaded('author', fn (): array => ['id' => $this->author->id, 'name' => $this->author->employee?->translatedName() ?? $this->author->name]),
            'published_at' => $this->published_at->toIso8601String(),
            'withdrawn_at' => $this->withdrawn_at?->toIso8601String(),
            'withdraw_reason' => $this->withdraw_reason,
            /** My state as a recipient (null when I'm not one). */
            'my_receipt' => $mine instanceof CircularRecipient ? [
                'read_at' => $mine->read_at?->toIso8601String(),
                'acknowledged_at' => $mine->acknowledged_at?->toIso8601String(),
            ] : null,
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
        ];
    }
}
