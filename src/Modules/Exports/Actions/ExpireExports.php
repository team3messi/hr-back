<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Support\Facades\Storage;
use Modules\Exports\Enums\ExportError;
use Modules\Exports\Enums\ExportStatus;
use Modules\Exports\Models\Export;
use Modules\Exports\Services\ExportSource;

/**
 * Q5(a): deletes export files (and their row-identity file) 24 h after they were built; the row is kept as `expired`.
 * Lead decision: an export still `running` 30 minutes after it started (a worker crash) is failed with `timeout`, so
 * it never blocks the requester's 2-running limit. Idempotent.
 */
final readonly class ExpireExports
{
    public const int RUNNING_TIMEOUT_MINUTES = 30;

    public function __construct(private RunExport $runs) {}

    public function handle(): int
    {
        $count = 0;

        Export::query()->where('status', ExportStatus::Running)
            ->where('updated_at', '<=', now()->subMinutes(self::RUNNING_TIMEOUT_MINUTES))
            ->chunkById(200, function ($exports) use (&$count): void {
                foreach ($exports as $export) {
                    $this->runs->fail($export, ExportError::Timeout);
                    $count++;
                }
            });

        Export::query()->where('status', ExportStatus::Done)->where('expires_at', '<=', now())
            ->chunkById(200, function ($exports) use (&$count): void {
                foreach ($exports as $export) {
                    if ($export->file_path !== null) {
                        Storage::disk('local')->delete([$export->file_path, ExportSource::keysPath($export->file_path)]);
                    }

                    $export->forceFill(['status' => ExportStatus::Expired, 'file_path' => null])->save();
                    $count++;
                }
            });

        return $count;
    }
}
