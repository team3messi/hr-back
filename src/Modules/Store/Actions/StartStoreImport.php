<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Settings;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Enums\StoreImportTemplate;
use Modules\Store\Jobs\BuildStoreImportPreviewJob;
use Modules\Store\Models\StoreImport;
use Modules\Store\Services\Import\RoomWorkbookParser;
use Modules\Store\Services\Import\WorkbookParser;
use Throwable;

/**
 * POST store/imports (§3 step 1, D9, §4 "File"): checks the workbook by content and the row limit (settings) BEFORE
 * anything is stored, keeps the file on the private disk, audits the upload (who, file name, size, rows), then builds
 * the preview at once, or as a queued job above QUEUE_ABOVE_ROWS rows (the uploader is notified when it is ready).
 * template=rooms reads the room inventory forms (ROOMS_PLAN R10) instead of the store workbook.
 */
final class StartStoreImport
{
    public const string DIRECTORY = 'store-imports';

    public function __construct(
        private readonly WorkbookParser $parser,
        private readonly RoomWorkbookParser $rooms,
        private readonly Settings $settings,
        private readonly AuditLogger $audit,
        private readonly BuildStoreImportPreview $preview,
    ) {}

    public function handle(User $user, UploadedFile $file, bool $updateDetails, StoreImportTemplate $template = StoreImportTemplate::Store): StoreImport
    {
        $path = $file->getRealPath();

        if ($path === false) {
            throw ValidationException::withMessages(['file' => __('store_import.file.not_xlsx')]);
        }

        $this->parser->assertWorkbook($path);
        $counts = $template === StoreImportTemplate::Rooms ? $this->rooms->count($path) : $this->parser->count($path);
        $max = (int) $this->settings->get('store_import_max_rows');

        foreach ($counts as $rows) {
            if ($rows > $max) {
                throw ValidationException::withMessages(['file' => __('store_import.file.too_many_rows', ['max' => $max])]);
            }
        }

        $id = Str::uuid7()->toString();
        $stored = Storage::disk('local')->putFileAs(self::DIRECTORY, $file, $id.'.xlsx');

        if ($stored === false) {
            throw ValidationException::withMessages(['file' => __('store_import.file.not_stored')]);
        }

        try {
            $import = DB::transaction(function () use ($id, $user, $file, $stored, $updateDetails, $counts, $template): StoreImport {
                $import = new StoreImport;
                $import->id = $id;
                $import->fill([
                    'uploaded_by_user_id' => $user->id,
                    'template' => $template,
                    'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'file_path' => $stored,
                    'file_size' => $file->getSize(),
                    'update_details' => $updateDetails,
                    'status' => StoreImportStatus::Processing,
                ])->save();

                $this->audit->record(AuditAction::StoreImportUploaded, $import, meta: [
                    'store_import_id' => $import->id,
                    'file_name' => $import->file_name,
                    'file_size' => $import->file_size,
                    'rows' => $counts,
                    'update_details' => $updateDetails,
                    'template' => $template->value,
                ], actorUserId: $user->id);

                return $import;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);

            throw $e;
        }

        if (array_sum($counts) > StoreImport::QUEUE_ABOVE_ROWS) {
            BuildStoreImportPreviewJob::dispatch($import->id, app()->getLocale());
        } else {
            $this->preview->handle($import);
        }

        return $import->refresh();
    }
}
