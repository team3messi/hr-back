<?php

declare(strict_types=1);

namespace Modules\Exports\Jobs;

use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Exports\Actions\RunExport;
use Modules\Exports\Enums\ExportError;
use Modules\Exports\Models\Export;
use Throwable;

/**
 * Builds an export. The payload is the export id and the request's language only (§6 item 5): filters live in the
 * exports row, row values never enter jobs / failed_jobs. While the requester already has 2 exports running it is released and retried (Q5(d)).
 */
final class RunExportJob implements ShouldQueue
{
    use Queueable;

    /** Seconds before a waiting export is tried again. */
    public const int WAIT_SECONDS = 20;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    /** @param  string  $locale  the language the export was requested in (values and headers as the requester saw the list) */
    public function __construct(public readonly string $exportId, public readonly string $locale) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(RunExport $action): void
    {
        $export = Export::query()->find($this->exportId);

        if ($export instanceof Export && $action->handle($export, $this->locale)) {
            $this->release(self::WAIT_SECONDS);
        }
    }

    public function failed(?Throwable $e): void
    {
        $export = Export::query()->find($this->exportId);

        if ($export instanceof Export) {
            app(RunExport::class)->fail($export, ExportError::Internal);
        }
    }
}
