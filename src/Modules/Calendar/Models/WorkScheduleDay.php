<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Database\Factories\WorkScheduleDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Shared\Concerns\Auditable;

/**
 * Working hours of a schedule version on one weekday (0 = Sunday ... 6 = Saturday).
 * A night shift (crosses_midnight) ends the next calendar day and belongs to the day it starts.
 *
 * @property string $id
 * @property string $work_schedule_version_id
 * @property int $weekday
 * @property string $starts_at
 * @property string $ends_at
 * @property bool $crosses_midnight
 */
#[Fillable(['work_schedule_version_id', 'weekday', 'starts_at', 'ends_at', 'crosses_midnight'])]
#[UseFactory(WorkScheduleDayFactory::class)]
final class WorkScheduleDay extends Model
{
    use Auditable;

    /** @use HasFactory<WorkScheduleDayFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<WorkScheduleVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(WorkScheduleVersion::class, 'work_schedule_version_id');
    }

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'crosses_midnight' => 'boolean',
        ];
    }
}
