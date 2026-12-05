<?php

declare(strict_types=1);

namespace Modules\Employees\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Shared\Concerns\Auditable;

/**
 * V52: one row of the editable employment / contract types list. The rest of the system refers to it by `code`
 * through the Modules\Employees\Enums\EmploymentType value.
 *
 * @property string $id
 * @property string $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property bool $requires_end_date
 * @property bool $is_active
 * @property int $position
 */
#[Fillable(['code', 'name_ar', 'name_en', 'requires_end_date', 'is_active', 'position'])]
final class EmploymentTypeRecord extends Model
{
    use Auditable;
    use HasUuids;

    protected $table = 'employment_types';

    public function name(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'en' ? ($this->name_en ?? $this->name_ar) : $this->name_ar;
    }

    protected function casts(): array
    {
        return ['requires_end_date' => 'boolean', 'is_active' => 'boolean', 'position' => 'integer'];
    }
}
