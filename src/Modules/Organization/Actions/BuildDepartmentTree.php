<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Organization\Models\Department;

/**
 * Loads all departments in one query and nests them (any depth) through the `children` relation.
 */
final class BuildDepartmentTree
{
    /** @return Collection<int, Department> the top-level departments, children nested */
    public function handle(?bool $active = null): Collection
    {
        $departments = Department::query()
            ->with('manager')
            ->when($active !== null, fn ($query) => $query->where('is_active', $active))
            ->orderBy('code')
            ->get();

        $byParent = $departments->groupBy(fn (Department $department): string => $department->parent_id ?? '');
        $ids = $departments->pluck('id')->flip();

        foreach ($departments as $department) {
            $department->setRelation('children', new Collection($byParent->get($department->id, collect())->all()));
        }

        // Roots: no parent, or a parent that was filtered out.
        return $departments
            ->filter(fn (Department $department): bool => $department->parent_id === null || ! $ids->has($department->parent_id))
            ->values();
    }
}
