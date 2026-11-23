<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Carbon\CarbonImmutable;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;

/**
 * An items-sheet row to apply. existingItemId set = update_details on that item (descriptive fields only; a null field
 * = keep it; unit / kind / track_serials are null when unchanged or locked); null = create a new item.
 */
final readonly class PlannedItem
{
    public function __construct(
        public int $row,
        public ?string $existingItemId,
        public string $nameAr,
        public ?string $categoryName,
        public ?StoreUnit $unit,
        public ?StoreItemKind $kind,
        public ?bool $trackSerials,
        public ?string $minStock,
        public ?string $notes,
        public ?string $openingQuantity,
        public ?CarbonImmutable $openingOn,
    ) {}
}
