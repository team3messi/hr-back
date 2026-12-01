<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendanceImportBatch;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/**
 * rows_total = rows_imported + rows_duplicate + rows_unmatched + rows_invalid.
 *
 * @mixin AttendanceImportBatch
 */
final class AttendanceImportBatchResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['importedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            'file_name' => $this->file_name,
            /** attlog | csv | json (rows sent by the frontend) */
            'format' => $this->format,
            /** Non-blank data lines (the CSV header isn't counted). */
            'rows_total' => $this->rows_total,
            /** New punches matched to an employee. */
            'rows_imported' => $this->rows_imported,
            /** Already stored (same fingerprint ID and time), ignored. */
            'rows_duplicate' => $this->rows_duplicate,
            /** New punches with an unknown fingerprint ID (see unmatched punches). */
            'rows_unmatched' => $this->rows_unmatched,
            /** Lines that couldn't be read. */
            'rows_invalid' => $this->rows_invalid,
            /** @var list<array{line: int, reason: string, message: string}> The first 20 invalid lines (1-based line numbers). reason: columns | fingerprint_id | punched_at | future | too_old | encoding. */
            'invalid_lines' => array_map(fn (array $line): array => [
                'line' => $line['line'],
                'reason' => $line['reason'],
                'message' => __('attendance_import.invalid.'.$line['reason']),
            ], $this->invalid_lines ?? []),
            /** @var int New punches stored, matched or not (rows_imported + rows_unmatched). */
            'inserted' => $this->rows_imported + $this->rows_unmatched,
            /** @var int Already stored, ignored (same as rows_duplicate). */
            'duplicates' => $this->rows_duplicate,
            /** @var list<FingerprintResource> Only on the upload answer: fingerprint IDs of this file that no employee holds yet. */
            'unmapped' => $this->whenLoaded('unmappedFingerprints', fn () => FingerprintResource::collection($this->resource->getRelation('unmappedFingerprints'))->resolve($request)),
            'imported_by_user_id' => $this->imported_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'imported_by' => Summaries::user($this->resource->importedBy, self::viewerOf($request)),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
