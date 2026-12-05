<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;
use UnexpectedValueException;

/**
 * Every fingerprint ID found on stored device / import punches (voided and quarantined ones excluded from the counts),
 * with its punch totals and the employee holding the ID (deleted employees included: they keep their ID). Most
 * recently seen first. Not paginated: there is one row per ID on the device, not per punch.
 */
final class ListFingerprints
{
    /**
     * @param  bool|null  $unmapped  true = only IDs no employee holds, false = only held IDs, null = all
     * @param  list<string>|null  $onlyIds  restrict to these (normalized) IDs
     * @param  string|null  $batchId  restrict to the IDs that appear in this import batch
     * @return list<array{fingerprint_id: string, punches_count: int, first_punched_at: CarbonImmutable, last_punched_at: CarbonImmutable, employee: array{id: string, name: string, employee_number: string|null}|null}>
     */
    public function handle(?bool $unmapped = null, ?array $onlyIds = null, ?string $batchId = null): array
    {
        $query = DB::table('attendance_punches as p')
            ->leftJoin('employees as e', 'e.fingerprint_id', '=', 'p.fingerprint_id')
            ->whereIn('p.source', ['device', 'import'])
            ->whereNull('p.voided_at')
            ->where(fn ($q) => $q->whereNull('p.quarantined_at')->orWhereNotNull('p.quarantine_released_at'))
            ->whereNotNull('p.fingerprint_id')
            ->groupBy('p.fingerprint_id', 'e.id', 'e.full_name_ar', 'e.employee_number')
            ->selectRaw('p.fingerprint_id as fingerprint_id, e.id as employee_id, e.full_name_ar as employee_name, e.employee_number as employee_number')
            ->selectRaw('count(*) as punches_count, min(p.punched_at) as first_punched_at, max(p.punched_at) as last_punched_at')
            ->orderByDesc('last_punched_at')
            ->orderBy('p.fingerprint_id');

        if ($unmapped === true) {
            $query->whereNull('e.id');
        } elseif ($unmapped === false) {
            $query->whereNotNull('e.id');
        }

        if ($onlyIds !== null) {
            $query->whereIn('p.fingerprint_id', $onlyIds);
        }

        if ($batchId !== null) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('attendance_punches as b')
                ->where('b.import_batch_id', $batchId)
                ->whereColumn('b.fingerprint_id', 'p.fingerprint_id'));
        }

        return array_values($query->get()->map(fn (stdClass $row): array => [
            'fingerprint_id' => $this->string($row, 'fingerprint_id'),
            'punches_count' => (int) $row->punches_count,
            'first_punched_at' => $this->time($row, 'first_punched_at'),
            'last_punched_at' => $this->time($row, 'last_punched_at'),
            'employee' => is_string($row->employee_id)
                ? [
                    'id' => $row->employee_id,
                    'name' => is_string($row->employee_name) ? $row->employee_name : '',
                    'employee_number' => is_string($row->employee_number) ? $row->employee_number : null,
                ]
                : null,
        ])->all());
    }

    private function string(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;

        if (! is_string($value)) {
            throw new UnexpectedValueException("Unexpected value for {$column}.");
        }

        return $value;
    }

    private function time(stdClass $row, string $column): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string($row, $column))->setTimezone(config()->string('app.timezone'));
    }
}
