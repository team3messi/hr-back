<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Organization\Models\Department;

/**
 * One node of the department tree, with its sub-departments nested in `children` (any depth).
 *
 * @mixin Department
 */
final class DepartmentTreeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $department = $this->resource;

        return [
            'id' => $department->id,
            'code' => $department->code,
            'name' => $department->name,
            'name_ar' => $department->name_ar,
            'name_en' => $department->name_en,
            'is_active' => $department->is_active,
            'parent_id' => $department->parent_id,
            /** @var array{id: string, name: string}|null */
            'manager' => $department->manager === null ? null : [
                'id' => $department->manager->id,
                'name' => $department->manager->translatedName(),
            ],
            /**
             * Sub-departments, same shape, any depth.
             *
             * @var list<DepartmentTreeResource>
             */
            'children' => self::collection($department->children),
        ];
    }
}
