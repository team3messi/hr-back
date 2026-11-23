<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Store\Enums\StoreImportRowStatus;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;
use Modules\Store\Models\StoreImportRow;
use Modules\Store\Services\Import\RoomImportValidator;
use Modules\Store\Services\Import\RoomWorkbookParser;
use Modules\Store\Services\Import\StoreImportNotifier;
use Modules\Store\Services\Import\StoreImportValidator;
use Modules\Store\Services\Import\WorkbookParser;
use Throwable;

/**
 * Parses the stored workbook into store_import_rows (cell values only), runs the validator, and opens the preview for
 * PREVIEW_MINUTES. Run inline for small files and by BuildStoreImportPreviewJob above QUEUE_ABOVE_ROWS rows (then the
 * uploader is notified, after re-checking them: L-SI1). A file that cannot be read marks the import failed and is deleted.
 */
final class BuildStoreImportPreview
{
    private const int CHUNK = 500;

    public function __construct(
        private readonly WorkbookParser $parser,
        private readonly StoreImportValidator $validator,
        private readonly RoomWorkbookParser $roomParser,
        private readonly RoomImportValidator $roomValidator,
        private readonly StoreImportNotifier $notifier,
    ) {}

    public function handle(StoreImport $import, bool $notify = false): void
    {
        if ($import->status !== StoreImportStatus::Processing || $import->file_path === null) {
            return;
        }

        // L-SI1 (as M-12 for exports): a queued preview re-checks its uploader when it runs; one who may no longer
        // import (deactivated, pending password change, lost store.import / inventory.manage) gets nothing parsed.
        if ($notify && ! ApplyStoreImport::uploaderMayApply($import->uploader, $import)) {
            Storage::disk('local')->delete($import->file_path);
            $import->forceFill(['status' => StoreImportStatus::Failed, 'file_path' => null, 'failure' => 'uploader_forbidden'])->save();

            return;
        }

        try {
            DB::transaction(function () use ($import): void {
                $import->rows()->delete();
                $now = now();
                $batch = [];

                $path = Storage::disk('local')->path((string) $import->file_path);

                foreach ($this->sheetRows($import, $path) as [$sheet, $number, $values]) {
                    $batch[] = [
                        'id' => Str::uuid7()->toString(),
                        'store_import_id' => $import->id,
                        'sheet' => $sheet,
                        'row' => $number,
                        'status' => StoreImportRowStatus::Ok->value,
                        'data' => json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (count($batch) >= self::CHUNK) {
                        StoreImportRow::query()->insert($batch);
                        $batch = [];
                    }
                }

                if ($batch !== []) {
                    StoreImportRow::query()->insert($batch);
                }

                $import->isRooms() ? $this->roomValidator->preview($import) : $this->validator->preview($import);
                $import->forceFill([
                    'status' => StoreImportStatus::PreviewReady,
                    'preview_ready_at' => $now,
                    'expires_at' => $now->copy()->addMinutes(StoreImport::PREVIEW_MINUTES),
                ])->save();
            });
        } catch (Throwable $e) {
            $this->fail($import, $e);

            return;
        }

        if ($notify) {
            $this->notifier->previewReady($import);
        }
    }

    /** @return iterable<int, array{0: string, 1: int, 2: array<string, mixed>}> */
    private function sheetRows(StoreImport $import, string $path): iterable
    {
        if ($import->isRooms()) {
            yield from $this->roomParser->rows($path);

            return;
        }

        foreach ($this->parser->rows($path) as [$sheet, $number, $values]) {
            yield [$sheet->value, $number, $values];
        }
    }

    private function fail(StoreImport $import, Throwable $e): void
    {
        report($e);

        if ($import->file_path !== null) {
            Storage::disk('local')->delete($import->file_path);
        }

        $import->forceFill(['status' => StoreImportStatus::Failed, 'file_path' => null, 'failure' => __('store_import.file.not_readable')])->save();
    }
}
