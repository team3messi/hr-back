<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;
use Modules\Store\Services\Decimal;

/**
 * R6: a room count compared with the room's records, per custody record: the expected quantity (the record's first
 * line), the counted quantity (all its lines) and the counted conditions. A record differs when the counted quantity is
 * not the expected one, or a counted condition is not the recorded one.
 */
final class RoomCountDifferences
{
    /**
     * @return array<string, array{expected: string, counted: string, conditions: array<string, string>, recorded: string|null, quantity_differs: bool, condition_differs: bool}>
     */
    public function perRecord(InventoryCount $count): array
    {
        $count->loadMissing('lines.record');
        $out = [];

        foreach ($count->lines->groupBy('custody_record_id') as $recordId => $lines) {
            /** @var InventoryCountLine $first */
            $first = $lines->first();
            $recorded = $first->record->condition?->value;
            $counted = '0';
            $conditions = [];

            foreach ($lines as $line) {
                $quantity = $line->counted_quantity ?? '0';
                $counted = Decimal::add($counted, $quantity);
                $condition = $line->condition ?? $recorded ?? '';
                $conditions[$condition] = Decimal::add($conditions[$condition] ?? '0', $quantity);
            }

            $conditions = array_filter($conditions, fn (string $q): bool => Decimal::cmp($q, '0') > 0);
            $out[(string) $recordId] = [
                'expected' => $first->expected_quantity,
                'counted' => $counted,
                'conditions' => $conditions,
                'recorded' => $recorded,
                'quantity_differs' => Decimal::cmp($counted, $first->expected_quantity) !== 0,
                'condition_differs' => array_keys($conditions) !== [] && array_keys($conditions) !== [$recorded ?? ''],
            ];
        }

        return $out;
    }

    public function any(InventoryCount $count): bool
    {
        foreach ($this->perRecord($count) as $record) {
            if ($record['quantity_differs'] || $record['condition_differs']) {
                return true;
            }
        }

        return false;
    }
}
