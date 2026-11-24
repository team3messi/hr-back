<?php

declare(strict_types=1);

namespace Modules\HrImports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\HrImports\Enums\HrImportKind;
use Modules\HrImports\Enums\HrImportRowStatus;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Jobs\BuildHrImportPreviewJob;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\HrImports\Services\HrWorkbookReader;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Settings;
use Throwable;

/**
 * POST hr-imports/{kind}: the workbook is checked by content and against the store import's row limit (setting
 * store_import_max_rows) BEFORE anything is stored; the file goes to the private disk, the rows' VALUES into
 * hr_import_rows, the upload is audited (kind, file name, row count: never a cell value), then the preview is built at
 * once, or by a queued job above HrImport::QUEUE_ABOVE_ROWS rows.
 */
final readonly class StartHrImport
{
    public const string DIRECTORY = 'hr-imports';

    public function __construct(
        private HrWorkbookReader $reader,
        private Settings $settings,
        private AuditLogger $audit,
        private BuildHrImportPreview $preview,
    ) {}

    public function handle(User $user, HrImportKind $kind, UploadedFile $file, ?CarbonImmutable $asOf): HrImport
    {
        $path = $file->getRealPath();

        if ($path === false) {
            throw ValidationException::withMessages(['file' => __('hr_import.file.not_xlsx')]);
        }

        $this->reader->assertWorkbook($path);
        $rows = iterator_to_array($this->reader->rows($path, $kind), false);
        $max = (int) $this->settings->get('store_import_max_rows');

        if (count($rows) > $max) {
            throw ValidationException::withMessages(['file' => __('hr_import.file.too_many_rows', ['max' => $max])]);
        }

        $id = Str::uuid7()->toString();
        $stored = Storage::disk('local')->putFileAs(self::DIRECTORY, $file, $id.'.xlsx');

        if ($stored === false) {
            throw ValidationException::withMessages(['file' => __('hr_import.file.not_stored')]);
        }

        try {
            $import = DB::transaction(function () use ($id, $user, $kind, $file, $stored, $asOf, $rows): HrImport {
                $import = new HrImport;
                $import->id = $id;
                $import->fill([
                    'uploaded_by_user_id' => $user->id,
                    'kind' => $kind,
                    'as_of' => $asOf?->toDateString(),
                    'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'file_path' => $stored,
                    'file_size' => (int) $file->getSize(),
                    'status' => HrImportStatus::Processing,
                ])->save();

                foreach ($rows as [$number, $values]) {
                    HrImportRow::query()->create(['hr_import_id' => $import->id, 'row' => $number, 'status' => HrImportRowStatus::Error, 'data' => $values]);
                }

                $this->audit->record(AuditAction::HrImportUploaded, $import, meta: [
                    'kind' => $kind->value,
                    'file_name' => $import->file_name,
                    'rows_total' => count($rows),
                ], actorUserId: $user->id);

                return $import;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);

            throw $e;
        }

        if (count($rows) > HrImport::QUEUE_ABOVE_ROWS) {
            BuildHrImportPreviewJob::dispatch($import->id, app()->getLocale());

            return $import;
        }

        return $this->preview->handle($import, first: true);
    }
}
