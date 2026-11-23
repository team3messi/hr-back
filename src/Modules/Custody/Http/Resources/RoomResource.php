<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Identity\Models\User;

/** @mixin Room */
final class RoomResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $access = app(RoomAccess::class);

        return [
            'id' => $this->id,
            /**
             * update: PATCH rooms/{id} with any field (HR); set_responsible: PATCH rooms/{id} with responsible_employee_id
             * (HR, or the head of the room's department for a non-general room).
             */
            'abilities' => [
                'update' => $viewer instanceof User && $access->mayManage($viewer),
                'set_responsible' => $viewer instanceof User && $access->maySetResponsible($viewer, $this->resource),
            ],
            'department_id' => $this->department_id,
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $this->department->id, 'name' => $this->department->name]),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'name' => $this->name,
            'code' => $this->code,
            /** Meeting room, kitchen, reception: a room of the HR department, always with a responsible. */
            'general' => $this->general,
            'responsible_employee_id' => $this->responsible_employee_id,
            /** The room's own responsible; null = the department's custody follower, else its head (R2). */
            'responsible' => $this->whenLoaded('responsible', fn (): ?array => $this->responsible === null ? null : [
                'id' => $this->responsible->id,
                'employee_number' => $this->responsible->employee_number,
                'name' => $this->responsible->translatedName(),
            ]),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
