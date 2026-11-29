<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Attendance\Actions\RecalculateAttendance;
use Modules\Attendance\Enums\PunchSource;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;

/**
 * Device punches for the demo employees (email `@demo.test`, local data only): a check-in and a check-out on each
 * working day of the company schedule, mostly on time, about one in eight late, about one in twenty-five absent.
 * The times of an employee's day are always the same (seeded by employee and date), and a punch already there is
 * skipped, so filling a range again adds only what is new: the check-out once the day's end has passed, the next day.
 * Only punches at or before now are written. The days are then calculated as usual (RecalculateAttendance).
 */
final class DemoAttendance
{
    public const string DOMAIN = '@demo.test';

    /** @var array<int, array{0: string, 1: string}>|null */
    private ?array $days = null;

    public function __construct(private readonly RecalculateAttendance $recalculate) {}

    /** @return array{employees: int, punches: int, days: int} */
    public function fill(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $employees = Employee::query()->where('status', EmployeeStatus::Active)
            ->where('email', 'like', '%'.self::DOMAIN)->whereNotNull('fingerprint_id')
            ->get(['id', 'fingerprint_id', 'hire_date']);

        if ($employees->isEmpty()) {
            return ['employees' => 0, 'punches' => 0, 'days' => 0];
        }

        $schedule = $this->scheduleDays();
        $now = CarbonImmutable::now();
        $to = $to->min($now)->startOfDay();
        $rows = [];

        foreach ($employees as $employee) {
            $hired = CarbonImmutable::parse($employee->hire_date)->startOfDay();

            for ($day = $from->startOfDay()->max($hired); $day->lte($to); $day = $day->addDay()) {
                $hours = $schedule[$day->dayOfWeek] ?? null;

                if ($hours === null) {
                    continue;
                }

                foreach ($this->punchesOf($employee->id, $day, $hours) as $at) {
                    if ($at->lte($now)) {
                        $rows[] = [
                            'id' => (string) Str::uuid7(), 'employee_id' => $employee->id, 'fingerprint_id' => $employee->fingerprint_id,
                            'punched_at' => $at, 'source' => PunchSource::Device->value, 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                }
            }
        }

        $written = 0;

        foreach (array_chunk($rows, 1000) as $chunk) {
            // A device punch already there (same fingerprint, same second) is kept: the unique index skips it.
            $written += DB::table('attendance_punches')->insertOrIgnore($chunk);
        }

        $days = $written === 0 ? 0 : $this->recalculate->handle(array_values($employees->map(fn (Employee $e): string => $e->id)->all()), $from, $to);

        return ['employees' => $employees->count(), 'punches' => $written, 'days' => $days];
    }

    /**
     * An employee's punches on a working day: none when absent, else the check-in and the check-out.
     *
     * @param  array{0: string, 1: string}  $hours
     * @return list<CarbonImmutable>
     */
    private function punchesOf(string $employeeId, CarbonImmutable $day, array $hours): array
    {
        $seed = crc32($employeeId.'|'.$day->toDateString());
        $pick = fn (int $salt, int $min, int $max): int => $min + (($seed >> $salt) ^ ($seed * ($salt + 7))) % ($max - $min + 1);

        if ($pick(1, 1, 100) <= 4) {
            return []; // absent
        }

        [$starts, $ends] = $hours;
        $late = $pick(3, 1, 100) <= 12 ? $pick(5, 10, 45) : $pick(7, -15, 4);

        return [
            CarbonImmutable::parse($day->toDateString().' '.$starts)->addMinutes($late)->addSeconds($pick(9, 0, 59)),
            CarbonImmutable::parse($day->toDateString().' '.$ends)->addMinutes($pick(11, -5, 30))->addSeconds($pick(13, 0, 59)),
        ];
    }

    /**
     * Weekday (0 = Sunday) => [starts_at, ends_at] of the company schedule's version in effect today; Sunday to
     * Thursday 08:00–15:00 when there is none.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function scheduleDays(): array
    {
        if ($this->days !== null) {
            return $this->days;
        }

        $today = CarbonImmutable::today()->toDateString();
        $assignment = DB::table('schedule_assignments')->where('scope', 'company')
            ->where('effective_from', '<=', $today)->orderByDesc('effective_from')->first();
        $version = $assignment === null ? null : DB::table('work_schedule_versions')->where('work_schedule_id', $assignment->work_schedule_id)
            ->where('effective_from', '<=', $today)->orderByDesc('effective_from')->first();
        $days = [];

        foreach ($version === null ? [] : DB::table('work_schedule_days')->where('work_schedule_version_id', $version->id)->get() as $row) {
            $days[(int) $row->weekday] = [substr((string) $row->starts_at, 0, 5), substr((string) $row->ends_at, 0, 5)];
        }

        return $this->days = $days !== [] ? $days : array_fill(0, 5, ['08:00', '15:00']);
    }

    /** The day of the latest demo punch (today when there is none): where a catch-up run starts. */
    public function resumeFrom(): CarbonImmutable
    {
        $last = DB::table('attendance_punches')
            ->join('employees', 'employees.id', '=', 'attendance_punches.employee_id')
            ->where('employees.email', 'like', '%'.self::DOMAIN)
            ->max('attendance_punches.punched_at');

        // That day again: its check-out may still be missing.
        return is_string($last) ? CarbonImmutable::parse($last)->startOfDay() : CarbonImmutable::today();
    }
}
