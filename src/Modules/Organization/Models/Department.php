<?php

declare(strict_types=1);

namespace Modules\Organization\Models;

use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;
use stdClass;

/**
 * Department in the organization tree. Its manager automatically gets department-manager
 * rights over the whole subtree (this department and all descendants).
 *
 * @property string $id
 * @property string|null $parent_id
 * @property string|null $manager_employee_id
 * @property string $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property bool $is_active
 * @property-read Department|null $parent
 * @property-read Employee|null $manager
 */
#[Fillable(['parent_id', 'manager_employee_id', 'code', 'name_ar', 'name_en', 'is_active'])]
#[UseFactory(DepartmentFactory::class)]
final class Department extends Model
{
    use Auditable;

    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    /** @return BelongsTo<Department, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Department, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'manager_employee_id');
    }

    /** @return HasMany<Employee, $this> */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * IDs of this department and all its descendants (recursive query, any depth).
     *
     * @return list<string>
     */
    public function subtreeIds(): array
    {
        return self::subtreeIdsOf([$this->id]);
    }

    /**
     * IDs of the given departments and all their descendants.
     *
     * @param  list<string>  $rootIds
     * @return list<string>
     */
    public static function subtreeIdsOf(array $rootIds): array
    {
        if ($rootIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($rootIds), '?'));

        $rows = DB::select(<<<SQL
            WITH RECURSIVE subtree AS (
                SELECT id FROM departments WHERE id IN ({$placeholders})
                UNION
                SELECT d.id FROM departments d JOIN subtree s ON d.parent_id = s.id
            )
            SELECT id FROM subtree
        SQL, $rootIds);

        return array_values(array_filter(array_map(fn (stdClass $row): mixed => $row->id, $rows), is_string(...)));
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
