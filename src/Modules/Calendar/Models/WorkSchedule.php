<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Database\Factories\WorkScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * A named schedule / shift (e.g. "Morning", "Night", "Ramadan") with hours per weekday.
 * Hours may only be placed on company working days (P1: weekend comes from settings).
 *
 * @property string $id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property bool $is_active
 */
#[Fillable(['name_ar', 'name_en', 'is_active'])]
#[UseFactory(WorkScheduleFactory::class)]
final class WorkSchedule extends Model
{
    use Auditable;

    /** @use HasFactory<WorkScheduleFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    /** @return HasMany<WorkScheduleDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(WorkScheduleDay::class)->orderBy('weekday');
    }

    /** @return HasMany<ScheduleAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(ScheduleAssignment::class);
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
