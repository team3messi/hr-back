<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Organization\Models\Department;

/**
 * Department (readable by every logged-in user: no personal data, manager shown by id + name only).
 *
 * @mixin Department
 */
final class DepartmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $department = $this->resource;

        return [
            'id' => $department->id,
            'code' => $department->code,
            /** Name in the request language (falls back to Arabic). */
            'name' => $department->name,
            'name_ar' => $department->name_ar,
            'name_en' => $department->name_en,
            'is_active' => $department->is_active,
            'parent_id' => $department->parent_id,
            /** @var array{id: string, name: string}|null */
            'parent' => $this->whenLoaded('parent', fn () => $department->parent === null ? null : [
                'id' => $department->parent->id,
                'name' => $department->parent->name,
            ]),
            'manager_employee_id' => $department->manager_employee_id,
            /** @var array{id: string, name: string}|null */
            'manager' => $this->whenLoaded('manager', fn () => $department->manager === null ? null : [
                'id' => $department->manager->id,
                'name' => $department->manager->translatedName(),
            ]),
            'created_at' => $department->created_at?->toIso8601String(),
            'updated_at' => $department->updated_at?->toIso8601String(),
        ];
    }
}
