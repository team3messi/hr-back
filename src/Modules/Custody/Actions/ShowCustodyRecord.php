<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Modules\Custody\Models\CustodyRecord;

/** One custody record with its handover record, returns, write-offs and inventory-count history. */
final class ShowCustodyRecord
{
    public function handle(CustodyRecord $record): CustodyRecord
    {
        return $record->load([
            'item', 'unit', 'handoverLine.handover.handedOverBy', 'holderEmployee', 'holderDepartment', 'returns', 'writeOffs',
            'countLines' => fn ($q) => $q->with('count')
                ->join('inventory_counts', 'inventory_counts.id', '=', 'inventory_count_lines.inventory_count_id')
                ->orderByDesc('inventory_counts.due_on')
                ->select('inventory_count_lines.*'),
        ])->loadSum('returns', 'quantity')
            ->loadSum(['writeOffs' => fn ($q) => $q->whereNull('custody_return_id')], 'quantity');
    }
}
