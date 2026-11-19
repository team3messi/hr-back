<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Carbon\CarbonInterface;
use Database\Factories\WorkScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * A named schedule / shift (e.g. "Morning", "Night", "Ramadan"). Its hours per weekday are versioned by
 * date (WorkScheduleVersion): the version with the latest effective_from on or before a date applies.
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

    /** @return HasMany<WorkScheduleVersion, $this> All versions, oldest first. */
    public function versions(): HasMany
    {
        return $this->hasMany(WorkScheduleVersion::class)->orderBy('effective_from');
    }

    /** @return HasOne<WorkScheduleVersion, $this> The version in effect today (none if every version starts later). */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(WorkScheduleVersion::class)->current();
    }

    /** The version in effect on the date (latest effective_from on or before it), from the loaded versions. */
    public function versionOn(CarbonInterface $date): ?WorkScheduleVersion
    {
        $day = $date->format('Y-m-d');

        return $this->versions
            ->filter(fn (WorkScheduleVersion $version): bool => $version->effective_from->toDateString() <= $day)
            ->sortByDesc(fn (WorkScheduleVersion $version): string => $version->effective_from->toDateString())
            ->first();
    }

    /** @return HasMany<ScheduleAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(ScheduleAssignment::class);
    }

    /** @return HasMany<ScheduleOverride, $this> */
    public function overrides(): HasMany
    {
        return $this->hasMany(ScheduleOverride::class);
    }

    /** True once any assignment or override (past, current or future) uses this schedule. */
    public function isInUse(): bool
    {
        return $this->assignments()->exists() || $this->overrides()->exists();
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
