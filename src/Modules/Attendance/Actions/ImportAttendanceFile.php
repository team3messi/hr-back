<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Models\AttendanceImportBatch;
use Modules\Attendance\Services\Import\AttendanceFileParser;
use Modules\Attendance\Services\Import\ImportFileException;
use Modules\Attendance\Services\Import\ImportFormat;
use Modules\Attendance\Services\Import\InvalidLine;
use Modules\Attendance\Services\Import\ParsedPunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Identity\Models\User;
use Modules\Shared\Support\FingerprintId;
use SplFileObject;

/**
 * T8 file import (fallback to the device push): parses an attlog / CSV file and stores its punches through
 * PunchRecorder (matching, duplicates, unmatched, recalculation). Invalid lines are counted, never fatal.
 *
 * - The file is streamed line by line and recorded in chunks of PunchRecorder::CHUNK_SIZE (each chunk its own short
 *   transaction), so memory stays flat and no long transaction holds locks. The affected dates are merged across
 *   chunks and recalculation is dispatched once per employee at the end. The batch is created first and its
 *   counters are updated after every chunk, so it always matches what is stored.
 * - Counts: rows_total = imported + duplicate + unmatched + invalid (blank lines and the CSV header aren't rows);
 *   rows_imported are new punches matched to an employee, rows_unmatched new punches with an unknown fingerprint ID.
 */
final class ImportAttendanceFile
{
    /** How many invalid lines are stored on the batch and reported back. */
    public const int REPORTED_INVALID_LINES = 20;

    public function __construct(
        private readonly AttendanceFileParser $parser,
        private readonly PunchRecorder $recorder,
    ) {}

    public function handle(UploadedFile $file, ?ImportFormat $format, ?string $importedByUserId): AttendanceImportBatch
    {
        try {
            $parsed = $this->parser->parse($this->lines(new SplFileObject($file->getRealPath(), 'rb')), $format);
        } catch (ImportFileException $e) {
            throw ValidationException::withMessages(['file' => __('attendance_import.'.$e->messageKey)]);
        }

        $batch = AttendanceImportBatch::query()->create([
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'format' => $parsed->format->value,
            'invalid_lines' => [],
            'imported_by_user_id' => $importedByUserId,
        ]);

        $counts = ['total' => 0, 'imported' => 0, 'duplicate' => 0, 'unmatched' => 0, 'invalid' => 0];
        // G-10 / H-04: the importer's OWN punches are refused (another HR member imports them).
        $ownPin = $this->ownFingerprint($importedByUserId);
        $invalidLines = [];
        /** @var array<string, array<string, true>> $datesByEmployee employee id => set of Y-m-d dates */
        $datesByEmployee = [];
        $chunk = [];

        foreach ($parsed->rows as $row) {
            $counts['total']++;

            if (! $row instanceof InvalidLine && $ownPin !== null && FingerprintId::normalize($row->fingerprintId) === $ownPin) {
                $row = new InvalidLine($row->line, 'own_punch');
            }

            if ($row instanceof InvalidLine) {
                $counts['invalid']++;

                if (count($invalidLines) < self::REPORTED_INVALID_LINES) {
                    $invalidLines[] = ['line' => $row->line, 'reason' => $row->reason];
                }

                continue;
            }

            $chunk[] = $row;

            if (count($chunk) === PunchRecorder::CHUNK_SIZE) {
                $this->record($batch, $chunk, $counts, $invalidLines, $datesByEmployee);
                $chunk = [];
            }
        }

        $this->record($batch, $chunk, $counts, $invalidLines, $datesByEmployee);

        // One recalculation per employee for the whole file, not one per chunk.
        $this->recorder->dispatchRecalculation(array_map(fn (array $dates): array => array_keys($dates), $datesByEmployee));

        return $batch;
    }

    /** The importer's own normalized fingerprint id, if they have an employee record with one. */
    private function ownFingerprint(?string $userId): ?string
    {
        $fingerprint = $userId === null ? null : User::query()->whereKey($userId)->first()?->employee?->fingerprint_id;

        return $fingerprint === null || $fingerprint === '' ? null : FingerprintId::normalize($fingerprint);
    }

    /**
     * Stores one chunk and saves the running counters on the batch.
     *
     * @param  list<ParsedPunch>  $chunk
     * @param  array{total: int, imported: int, duplicate: int, unmatched: int, invalid: int}  $counts
     * @param  list<array{line: int, reason: string}>  $invalidLines
     * @param  array<string, array<string, true>>  $datesByEmployee
     */
    private function record(AttendanceImportBatch $batch, array $chunk, array &$counts, array $invalidLines, array &$datesByEmployee): void
    {
        ['counts' => $recorded, 'dates' => $dates] = $this->recorder->recordWithoutDispatch(
            array_map(fn (ParsedPunch $punch): array => [
                'fingerprint_id' => $punch->fingerprintId,
                'punched_at' => $punch->punchedAt,
                'raw' => ['line' => $punch->line, 'text' => $punch->text],
            ], $chunk),
            PunchSource::Import,
            importBatchId: $batch->id,
        );

        $counts['imported'] += $recorded['inserted'] - $recorded['unmatched'];
        $counts['duplicate'] += $recorded['duplicate'];
        $counts['unmatched'] += $recorded['unmatched'];

        foreach ($dates as $employeeId => $employeeDates) {
            foreach ($employeeDates as $date) {
                $datesByEmployee[$employeeId][$date] = true;
            }
        }

        $batch->update([
            'rows_total' => $counts['total'],
            'rows_imported' => $counts['imported'],
            'rows_duplicate' => $counts['duplicate'],
            'rows_unmatched' => $counts['unmatched'],
            'rows_invalid' => $counts['invalid'],
            'invalid_lines' => $invalidLines,
        ]);
    }

    /**
     * The file's lines, read one at a time, keyed by 1-based line number.
     *
     * @return Generator<int, string>
     */
    private function lines(SplFileObject $file): Generator
    {
        $number = 0;

        while (! $file->eof()) {
            $line = $file->fgets();
            $number++;

            yield $number => $line;
        }
    }
}
