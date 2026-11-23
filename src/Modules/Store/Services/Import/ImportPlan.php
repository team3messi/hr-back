<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

/**
 * The validated import (StoreImportValidator::plan). Skipped rows are absent; handovers come oldest first (date, then
 * row). Apply only when errors is empty (it also lists every row still needing a choice).
 */
final readonly class ImportPlan
{
    /**
     * @param  list<ImportRowError>  $errors
     * @param  list<PlannedItem>  $items
     * @param  list<PlannedHandover>  $handovers
     */
    public function __construct(
        public array $errors,
        public array $items,
        public array $handovers,
    ) {}
}
