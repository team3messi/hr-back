<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Modules\Shared\Concerns\Auditable;

/**
 * A dated version of a schedule's hours (owner decision 2026-11-19). The version that applies on a
 * date is the one with the latest effective_from on or before it; before the first version the
 * schedule has no hours. Past dates keep the hours of the version in effect then.
 *
 * @property string $id
 * @property string $work_schedule_id
 * @property Carbon $effective_from
 */
#[Fillable(['effective_from'])]
final class WorkScheduleVersion extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<WorkSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class, 'work_schedule_id');
    }

    /** @return HasMany<WorkScheduleDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(WorkScheduleDay::class)->orderBy('weekday');
    }

    /**
     * Versions in effect today: for each schedule, the one with the latest effective_from on or before today.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $today = today()->toDateString();

        $query->where('work_schedule_versions.effective_from', fn (QueryBuilder $latest) => $latest
            ->selectRaw('max(cv.effective_from)')
            ->from('work_schedule_versions as cv')
            ->whereColumn('cv.work_schedule_id', 'work_schedule_versions.work_schedule_id')
            ->where('cv.effective_from', '<=', $today));
    }

    /**
     * Versions in effect today or starting later (past versions excluded).
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrentOrFuture(Builder $query): void
    {
        $query->where(fn (Builder $relevant) => $relevant
            ->where('work_schedule_versions.effective_from', '>', today()->toDateString())
            ->orWhere(fn (Builder $current) => $current->current()));
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
        ];
    }
}
