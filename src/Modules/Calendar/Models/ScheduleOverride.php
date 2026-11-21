<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Database\Factories\ScheduleOverrideFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * Temporary date-range schedule (e.g. Ramadan) that replaces normal schedules during the period,
 * for everyone or only for the listed departments/employees (targets).
 *
 * @property string $id
 * @property string $work_schedule_id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property bool $applies_to_everyone
 * @property string $approval_status H-31: pending | approved (a company-wide override covering past dates needs a second person)
 * @property string|null $requested_by_user_id
 * @property string|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $created_at
 * @property-read WorkSchedule $schedule
 */
#[Fillable(['work_schedule_id', 'name_ar', 'name_en', 'starts_on', 'ends_on', 'applies_to_everyone', 'approval_status', 'requested_by_user_id', 'approved_by_user_id', 'approved_at'])]
#[UseFactory(ScheduleOverrideFactory::class)]
final class ScheduleOverride extends Model
{
    public const string PENDING = 'pending';

    public const string APPROVED = 'approved';

    public function isPending(): bool
    {
        return $this->approval_status === self::PENDING;
    }

    use Auditable;

    /** @use HasFactory<ScheduleOverrideFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    /** @return BelongsTo<WorkSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class, 'work_schedule_id');
    }

    /** @return HasMany<ScheduleOverrideTarget, $this> */
    public function targets(): HasMany
    {
        return $this->hasMany(ScheduleOverrideTarget::class);
    }

    /**
     * Overrides whose period covers the date (Y-m-d).
     *
     * @param  Builder<self>  $query
     */
    public function scopeActiveOn(Builder $query, string $date): void
    {
        $query->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date);
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'approved_at' => 'datetime',
            'applies_to_everyone' => 'boolean',
        ];
    }
}
