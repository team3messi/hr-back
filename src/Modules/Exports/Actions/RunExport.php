<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Modules\Exports\Enums\ExportError;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;
use Modules\Exports\Enums\ExportStatus;
use Modules\Exports\Models\Export;
use Modules\Exports\Services\ColumnLabels;
use Modules\Exports\Services\ExportNotifier;
use Modules\Exports\Services\ExportSource;
use Modules\Exports\Services\ExportTable;
use Modules\Exports\Services\ListSource;
use Modules\Exports\Services\PdfExportWriter;
use Modules\Exports\Services\ReportSource;
use Modules\Exports\Services\RoomInventorySource;
use Modules\Exports\Services\RowFlattener;
use Modules\Exports\Services\StoreWorkbookSource;
use Modules\Exports\Services\XlsxExportWriter;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Throwable;

/**
 * Builds one queued export. Q5(d): while 2 of the requester's exports are running it waits (the job is released).
 * M-12: the list is read again, as the requester, NOW: a requester who lost the list fails the export (`forbidden`),
 * no file. Q5(b): more than 50,000 rows fails it (`row_limit_exceeded`), no partial file. The file lives 24 h (Q5(a)).
 */
final readonly class RunExport
{
    public const int MAX_ROWS = 50000;

    public const int MAX_RUNNING_PER_USER = 2;

    public const int LIFETIME_HOURS = 24;

    public function __construct(
        private ListSource $source,
        private ReportSource $reports,
        private StoreWorkbookSource $workbook,
        private RoomInventorySource $rooms,
        private RowFlattener $flattener,
        private ColumnLabels $labels,
        private XlsxExportWriter $xlsx,
        private PdfExportWriter $pdf,
        private ExportNotifier $notifier,
        private AuditLogger $audit,
    ) {}

    /** V28: printable documents are always Arabic (right to left), whatever the request's or the user's language. */
    public const string DOCUMENT_LOCALE = 'ar';

    /**
     * Builds the export; true when it must wait (2 of the requester's exports are running) and be tried again.
     * A PDF is always built in Arabic (V28); a spreadsheet in the requester's language.
     */
    public function handle(Export $export, string $locale): bool
    {
        $locale = $export->format === ExportFormat::Pdf ? self::DOCUMENT_LOCALE : $locale;

        $start = DB::transaction(function () use ($export): ?bool {
            // One requester's exports start one at a time (the user row is the lock), so the cap of 2 holds.
            User::query()->whereKey($export->user_id)->lockForUpdate()->first();
            $running = Export::query()->where('user_id', $export->user_id)->where('status', ExportStatus::Running)
                ->whereKeyNot($export->id)->count();

            if ($running >= self::MAX_RUNNING_PER_USER) {
                return null;
            }

            $claimed = Export::query()->whereKey($export->id)->where('status', ExportStatus::Queued)
                ->update(['status' => ExportStatus::Running, 'updated_at' => now()]);

            return $claimed === 1;
        });

        if ($start !== true) {
            return $start === null; // null: wait; false: another worker took it, or it is no longer queued
        }

        $export->refresh();
        $user = User::query()->find($export->user_id);

        if (! $user instanceof User || ! $this->source->mayExport($user, $export->list_key)) {
            $this->fail($export, ExportError::Forbidden);

            return false;
        }

        $table = new ExportTable;
        $local = null;
        $keys = [];

        try {
            $local = (string) tempnam(sys_get_temp_dir(), 'export-file-');

            if ($export->list_key === ExportList::RoomInventory) {
                // R10: one sheet per room in the paper form's layout, within the requester's rooms (scope, then filters).
                $forms = $this->rooms->build($user, $export->filterValues(), self::MAX_ROWS);

                if ($forms === null) {
                    $this->fail($export, ExportError::RowLimitExceeded);

                    return false;
                }

                $this->xlsx->writeForms($forms, $local, $this->title($export, $locale));
                $rowCount = array_sum(array_map(fn (array $rows): int => max(0, count($rows) - 5), $forms));
                $keys = array_fill_keys($this->rooms->keys($user, $export->filterValues()) ?? [], true);
            } elseif ($export->list_key->isWorkbook()) {
                // D8: the two sheets of the store workbook, read from the store (xlsx only, no filters).
                $sheets = $this->workbook->build(self::MAX_ROWS);

                if ($sheets === null) {
                    $this->fail($export, ExportError::RowLimitExceeded);

                    return false;
                }

                $this->xlsx->writeSheets($sheets, $local, $this->title($export, $locale));
                $rowCount = array_sum(array_map(fn (array $sheet): int => count($sheet['rows']), $sheets));
            } else {
                foreach ($this->pages($user, $export, $locale) as $page) {
                    if ($page['status'] !== 200) {
                        $this->fail($export, $page['status'] === 422 ? ExportError::InvalidFilters : ExportError::Forbidden);

                        return false;
                    }

                    if ($page['total'] !== null && $page['total'] > self::MAX_ROWS) {
                        $this->fail($export, ExportError::RowLimitExceeded);

                        return false;
                    }

                    foreach ($page['rows'] as $row) {
                        $key = ListSource::rowKey($row);

                        if ($key !== null) {
                            $keys[$key] = true;
                        }

                        foreach ($this->flattener->flatten($row) as $flat) {
                            $table->add($flat);
                        }
                    }

                    if ($table->count() > self::MAX_ROWS) {
                        $this->fail($export, ExportError::RowLimitExceeded);

                        return false;
                    }
                }

                $labels = $this->labels->for($table->columns(), $locale);
                $title = $this->title($export, $locale);

                match ($export->format) {
                    ExportFormat::Xlsx => $this->xlsx->write($table, $labels, $local, $title),
                    ExportFormat::Pdf => $this->pdf->write($table, $labels, $local, $title, $locale === 'ar'),
                    ExportFormat::Json => throw new LogicException('A JSON export is never queued.'),
                };
                $rowCount = $table->count();
            }

            $path = "exports/{$export->user_id}/{$export->id}.{$export->format->value}";
            $stream = fopen($local, 'rb');

            if ($stream === false || ! Storage::disk('local')->put($path, $stream)) {
                $this->fail($export, ExportError::Internal);

                return false;
            }

            if (is_resource($stream)) {
                fclose($stream);
            }

            // The rows' identities, re-checked at every download (the requester must still be given those rows).
            $identities = $export->list_key === ExportList::RoomInventory ? array_keys($keys) : ($export->list_key->isWorkbook() ? [] : ($export->list_key->isReport()
                ? ($this->reports->keys($user, $export->list_key, $export->filterValues(), $locale) ?? [])
                : array_keys($keys)));
            Storage::disk('local')->put(ExportSource::keysPath($path), json_encode($identities, JSON_THROW_ON_ERROR));

            $finished = now();
            // Only while still running: an export already failed meanwhile (timeout) stays failed, its file removed.
            $saved = Export::query()->whereKey($export->id)->where('status', ExportStatus::Running)->update([
                'status' => ExportStatus::Done,
                'row_count' => $rowCount,
                'file_path' => $path,
                'file_size' => Storage::disk('local')->size($path),
                'error_code' => null,
                'finished_at' => $finished,
                'expires_at' => $finished->copy()->addHours(self::LIFETIME_HOURS),
                'updated_at' => $finished,
            ]);

            if ($saved !== 1) {
                Storage::disk('local')->delete([$path, ExportSource::keysPath($path)]);

                return false;
            }

            $export->refresh();

            $this->completed($export, $rowCount, null);
            $this->notifier->ready($export);

            return false;
        } catch (Throwable $e) {
            report($e);

            $this->fail($export, ExportError::Internal);

            return false;
        } finally {
            $table->discard();

            if (is_string($local) && is_file($local)) {
                unlink($local);
            }
        }
    }

    /**
     * The rows to write, page by page: a list through its own route, a report in one block (ReportSource).
     *
     * @return iterable<array{status: int, rows: list<array<mixed>>, total: int|null}>
     */
    private function pages(User $user, Export $export, string $locale): iterable
    {
        if (! $export->list_key->isReport()) {
            return $this->source->pages($user, $export->list_key, $export->filterValues(), $locale);
        }

        $report = $this->reports->build($user, $export->list_key, $export->filterValues(), $locale, self::MAX_ROWS);

        return [['status' => $report['status'], 'rows' => $report['rows'], 'total' => $report['overflow'] ? self::MAX_ROWS + 1 : null]];
    }

    /** Marks a queued / running export failed (never one that finished), without a file, and tells the requester. */
    public function fail(Export $export, ExportError $error): void
    {
        $changed = Export::query()->whereKey($export->id)
            ->whereIn('status', [ExportStatus::Queued, ExportStatus::Running])
            ->update([
                'status' => ExportStatus::Failed,
                'error_code' => $error->value,
                'file_path' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if ($changed === 1) {
            $this->completed($export, null, $error);
            $this->notifier->failed($export->refresh());
        }
    }

    /** §6 item 1: who / list / filters / ROW COUNT (never row values), once the export finished or failed. */
    private function completed(Export $export, ?int $rows, ?ExportError $error): void
    {
        $meta = [
            'list' => $export->list_key->value,
            'format' => $export->format->value,
            'filters' => $export->filterValues(),
            'row_count' => $rows,
        ];

        $this->audit->record(AuditAction::ExportCompleted, $export, meta: $error === null ? $meta : [...$meta, 'error_code' => $error->value], actorUserId: $export->user_id);
    }

    private function title(Export $export, string $locale): string
    {
        $title = __('exports.lists.'.$export->list_key->value, [], $locale);

        return is_string($title) ? $title : $export->list_key->value;
    }
}
