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
            /** update: PATCH rooms/{id} with any field (HR). */
            'abilities' => [
                'update' => $viewer instanceof User && $access->mayManage($viewer),
            ],
            'department_id' => $this->department_id,
            'department' => $this->whenLoaded('department', fn (): array => ['id' => $this->department->id, 'name' => $this->department->name]),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'name' => $this->name,
            'code' => $this->code,
            /** Meeting room, kitchen, reception: a room of the HR department. */
            'general' => $this->general,
            /**
             * Active employees whose room this is (R8); present on a single room, `members_count` on the list.
             *
             * @var list<array{id: string, employee_number: string, name: string}>
             */
            'members' => $this->whenLoaded('members', fn (): array => $this->members->map(fn ($e): array => [
                'id' => $e->id,
                'employee_number' => $e->employee_number,
                'name' => $e->translatedName(),
            ])->all()),
            'members_count' => $this->whenCounted('members'),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
