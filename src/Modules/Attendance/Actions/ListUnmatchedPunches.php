<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use stdClass;
use UnexpectedValueException;

/**
 * T8: unmatched punches (no employee, not voided) grouped by fingerprint ID, most recently seen first.
 */
final class ListUnmatchedPunches
{
    /** @return LengthAwarePaginator<int, array{fingerprint_id: string, punches_count: int, first_punched_at: CarbonImmutable, last_punched_at: CarbonImmutable}> */
    public function handle(int $perPage): LengthAwarePaginator
    {
        $page = DB::table('attendance_punches')
            ->whereNull('employee_id')
            ->whereNull('voided_at')
            // Quarantined device punches wait in HR's quarantine list first (G-04).
            ->where(fn ($q) => $q->whereNull('quarantined_at')->orWhereNotNull('quarantine_released_at'))
            ->whereNotNull('fingerprint_id')
            ->groupBy('fingerprint_id')
            ->select('fingerprint_id')
            ->selectRaw('count(*) as punches_count, min(punched_at) as first_punched_at, max(punched_at) as last_punched_at')
            ->orderByDesc('last_punched_at')
            ->orderBy('fingerprint_id')
            ->paginate($perPage);

        return $page->through(fn (stdClass $row): array => [
            'fingerprint_id' => $this->string($row, 'fingerprint_id'),
            'punches_count' => $this->int($row, 'punches_count'),
            'first_punched_at' => $this->time($row, 'first_punched_at'),
            'last_punched_at' => $this->time($row, 'last_punched_at'),
        ]);
    }

    private function string(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;

        if (! is_string($value)) {
            throw new UnexpectedValueException("Unexpected value for {$column}.");
        }

        return $value;
    }

    private function int(stdClass $row, string $column): int
    {
        $value = $row->{$column} ?? null;

        if (! is_int($value)) {
            throw new UnexpectedValueException("Unexpected value for {$column}.");
        }

        return $value;
    }

    private function time(stdClass $row, string $column): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string($row, $column))->setTimezone(config('app.timezone'));
    }
}
