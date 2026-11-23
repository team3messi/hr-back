<?php

declare(strict_types=1);

namespace Modules\Circulars\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Circulars\Models\CircularRecipient;

/** @mixin CircularRecipient */
final class CircularRecipientResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'employee' => $this->whenLoaded('employee', fn (): array => ['id' => $this->employee->id, 'name' => $this->employee->translatedName()]),
            'department_id' => $this->department_id,
            /** The recipient's department at publication. */
            'department' => $this->whenLoaded('department', fn (): ?array => $this->department === null ? null : ['id' => $this->department->id, 'name' => $this->department->name]),
            'read_at' => $this->read_at?->toIso8601String(),
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
        ];
    }
}
