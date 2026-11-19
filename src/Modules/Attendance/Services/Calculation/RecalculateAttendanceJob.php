<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Attendance\Actions\RecalculateAttendance;

/**
 * Wide recalculations (holidays, weekend, schedules, assignments, overrides, settings) run on the queue. Identical
 * jobs waiting in the queue are merged (ShouldBeUnique), e.g. a schedule version saved with its 6 day rows.
 */
final class RecalculateAttendanceJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 600;

    /** @param  list<string>|null  $employeeIds  null = everyone employed in the range */
    public function __construct(
        public ?array $employeeIds,
        public string $from,
        public string $to,
    ) {}

    public function uniqueId(): string
    {
        $ids = $this->employeeIds ?? ['*'];
        sort($ids);

        return hash('sha256', implode(',', $ids).'|'.$this->from.'|'.$this->to);
    }

    public function handle(RecalculateAttendance $action): void
    {
        $action->handle($this->employeeIds, CarbonImmutable::parse($this->from), CarbonImmutable::parse($this->to));
    }
}
