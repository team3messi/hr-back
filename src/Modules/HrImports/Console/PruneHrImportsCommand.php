<?php

declare(strict_types=1);

namespace Modules\HrImports\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Models\HrImport;

/** Expired previews (30 minutes after they were ready) become `expired`: their file and parsed rows are deleted. */
final class PruneHrImportsCommand extends Command
{
    protected $signature = 'hr:imports-prune';

    protected $description = 'Expire HR import previews older than 30 minutes and delete their files and rows';

    public function handle(): int
    {
        HrImport::query()
            ->whereIn('status', [HrImportStatus::PreviewReady, HrImportStatus::Processing, HrImportStatus::Failed])
            ->where(fn ($q) => $q->where('expires_at', '<', now())->orWhere(fn ($old) => $old->whereNull('expires_at')->where('created_at', '<', now()->subDay())))
            ->get()
            ->each(function (HrImport $import): void {
                if ($import->file_path !== null) {
                    Storage::disk('local')->delete($import->file_path);
                }

                $import->rows()->delete();
                $import->forceFill(['status' => HrImportStatus::Expired, 'file_path' => null])->save();
            });

        return self::SUCCESS;
    }
}
