<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;

/** The counter fills in counted quantities / condition / notes of an OPEN count (any subset of its lines). */
final class SaveInventoryCountLines
{
    /** @param  list<array{id: string, counted_quantity: string, condition: string|null, note: string|null}>  $lines */
    public function handle(InventoryCount $count, array $lines): InventoryCount
    {
        return DB::transaction(function () use ($count, $lines): InventoryCount {
            $locked = InventoryCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($locked->status !== CountStatus::Open) {
                throw ValidationException::withMessages(['count' => __('custody.count_not_open')]);
            }

            foreach ($lines as $i => $data) {
                $line = InventoryCountLine::query()->where('inventory_count_id', $locked->id)->find($data['id']);

                if (! $line instanceof InventoryCountLine) {
                    throw ValidationException::withMessages(["lines.{$i}.id" => __('custody.line_not_in_count')]);
                }

                $line->update(['counted_quantity' => $data['counted_quantity'], 'condition' => $data['condition'], 'note' => $data['note']]);
            }

            return $locked->load('lines.record');
        });
    }
}
