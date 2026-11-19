<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\InventoryCountScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Custody\Enums\CountFrequency;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;

/**
 * Administration's periodic count schedule for shared custody (K7). department_id null = every department that
 * holds shared custody.
 *
 * @property string $id
 * @property string|null $department_id
 * @property CountFrequency $frequency
 * @property Carbon $next_due_on
 * @property bool $is_active
 * @property-read Department|null $department
 */
#[Fillable(['department_id', 'frequency', 'next_due_on', 'is_active'])]
#[UseFactory(InventoryCountScheduleFactory::class)]
final class InventoryCountSchedule extends Model
{
    use Auditable;

    /** @use HasFactory<InventoryCountScheduleFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    protected function casts(): array
    {
        return [
            'frequency' => CountFrequency::class,
            'next_due_on' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
