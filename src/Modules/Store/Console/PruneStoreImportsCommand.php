<?php

declare(strict_types=1);

namespace Modules\Store\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;

/**
 * The expiry sweep (§4 "File"): previews past their 30 minutes become `expired` (their rows and file deleted, the
 * import answers 404 from then on); failed imports and imports stuck in processing for a day lose their file and rows;
 * an applied import's file is deleted if the apply left it. The import record stays (the audit refers to it).
 */
final class PruneStoreImportsCommand extends Command
{
    protected $signature = 'store:imports-prune';

    protected $description = 'Expire store-workbook previews older than 30 minutes and delete their files';

    public function handle(): int
    {
        $count = 0;
        $expired = StoreImport::query()
            ->where(fn ($q) => $q->where('status', StoreImportStatus::PreviewReady)->where('expires_at', '<', now()))
            ->orWhere(fn ($q) => $q->where('status', StoreImportStatus::Processing)->where('created_at', '<', now()->subDay()));

        foreach ($expired->lazyById() as $import) {
            $this->clear($import, StoreImportStatus::Expired);
            $count++;
        }

        $leftovers = StoreImport::query()->whereIn('status', [StoreImportStatus::Failed, StoreImportStatus::Applied, StoreImportStatus::Expired])->whereNotNull('file_path');

        foreach ($leftovers->lazyById() as $import) {
            $this->clear($import, $import->status);
        }

        $this->info("{$count} store import preview(s) expired.");

        return self::SUCCESS;
    }

    private function clear(StoreImport $import, StoreImportStatus $status): void
    {
        if ($import->file_path !== null) {
            Storage::disk('local')->delete($import->file_path);
        }

        if ($status !== StoreImportStatus::Applied) {
            $import->rows()->delete();
        }

        $import->forceFill(['status' => $status, 'file_path' => null])->save();
    }
}
