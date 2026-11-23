<?php

declare(strict_types=1);

namespace Modules\Store\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A store workbook import was applied (D3): one custody summary per recipient; the uploader hears of a queued apply. */
final readonly class StoreImportApplied implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $importId, public bool $queued = false) {}
}
