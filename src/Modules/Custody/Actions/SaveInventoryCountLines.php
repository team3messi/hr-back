<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;

/**
 * The counter fills in counted quantities / condition / notes of an OPEN count (any subset of its lines).
 *
 * A room count (R5, R6) may split a record's counted quantity by condition (`conditions`): the record's first line keeps
 * its expected quantity and takes the first part; each other part is an extra line of the same record (expected 0).
 * Saving a record again replaces its parts. A room line without a condition keeps the recorded one.
 */
final class SaveInventoryCountLines
{
    /** @param  list<array{id: string, counted_quantity: string, condition: string|null, conditions?: list<array{condition: string, quantity: string}>|null, note: string|null}>  $lines */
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

                if ($locked->room_id === null) {
                    $line->update(['counted_quantity' => $data['counted_quantity'], 'condition' => $data['condition'], 'note' => $data['note']]);

                    continue;
                }

                $this->saveRoomRecord($locked, $line, $data);
            }

            return $locked->load('lines.record');
        });
    }

    /** @param  array{id: string, counted_quantity: string, condition: string|null, conditions?: list<array{condition: string, quantity: string}>|null, note: string|null}  $data */
    private function saveRoomRecord(InventoryCount $count, InventoryCountLine $line, array $data): void
    {
        $recordLines = InventoryCountLine::query()->where('inventory_count_id', $count->id)
            ->where('custody_record_id', $line->custody_record_id)->orderBy('created_at')->orderBy('id')->get();
        $primary = $recordLines->first() ?? $line;
        $recorded = $primary->record->condition?->value;
        $parts = $data['conditions'] ?? null;
        $parts ??= [['condition' => $data['condition'] ?? $recorded, 'quantity' => $data['counted_quantity']]];

        InventoryCountLine::query()->whereKey($recordLines->pluck('id')->reject(fn (string $id): bool => $id === $primary->id)->all())->delete();

        foreach ($parts as $n => $part) {
            $values = ['counted_quantity' => $part['quantity'], 'condition' => $part['condition'], 'note' => $data['note']];

            if ($n === 0) {
                $primary->update($values);

                continue;
            }

            InventoryCountLine::query()->create([
                ...$values,
                'inventory_count_id' => $count->id,
                'custody_record_id' => $primary->custody_record_id,
                'expected_quantity' => '0',
            ]);
        }
    }
}
