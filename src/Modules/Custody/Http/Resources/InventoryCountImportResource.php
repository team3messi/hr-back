<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Modules\Custody\Models\InventoryCount;

/**
 * V49: the count filled from a file, with `meta.import`: what the file gave and what it could not place.
 *
 * @mixin InventoryCount
 */
final class InventoryCountImportResource extends InventoryCountResource
{
    /** @param  array{file: array{id: string, name: string, format: string}, rows_read: int, rows_matched: int, unmatched: list<array{row: int, item: string, reason: string, message: string}>, warnings: list<array{row: int, item: string, reason: string, message: string}>, not_in_file: list<string>}  $report */
    public function __construct(InventoryCount $count, private readonly array $report)
    {
        parent::__construct($count);
    }

    /** @return array<string, mixed> */
    public function with(Request $request): array
    {
        return ['meta' => ['import' => $this->importReport()]];
    }

    /**
     * `unmatched`: rows that matched no line (reason: item_missing, quantity_invalid, item_not_found, duplicate_item,
     * conditions_conflict); `warnings`: rows used but with something ignored (condition_unknown); `not_in_file`: names of
     * the count's items the file did not mention (their lines are unchanged).
     *
     * @return array{file: array{id: string, name: string, format: string}, rows_read: int, rows_matched: int, unmatched: list<array{row: int, item: string, reason: string, message: string}>, warnings: list<array{row: int, item: string, reason: string, message: string}>, not_in_file: list<string>}
     */
    private function importReport(): array
    {
        return $this->report;
    }
}
