<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\InventoryCountLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One custody record in a count: the quantity expected (open quantity when the count opened) and the one counted.
 *
 * @property string $id
 * @property string $inventory_count_id
 * @property string $custody_record_id
 * @property string $expected_quantity decimal(12,3)
 * @property string|null $counted_quantity decimal(12,3)
 * @property string|null $condition good | damaged; a room count: new | used | damaged (several lines per record when split)
 * @property string|null $note
 * @property-read CustodyRecord $record
 * @property-read InventoryCount $count
 */
#[Fillable(['inventory_count_id', 'custody_record_id', 'expected_quantity', 'counted_quantity', 'condition', 'note'])]
#[UseFactory(InventoryCountLineFactory::class)]
final class InventoryCountLine extends Model
{
    /** @use HasFactory<InventoryCountLineFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<CustodyRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(CustodyRecord::class, 'custody_record_id');
    }

    /** @return BelongsTo<InventoryCount, $this> */
    public function count(): BelongsTo
    {
        return $this->belongsTo(InventoryCount::class, 'inventory_count_id');
    }

    protected function casts(): array
    {
        return [
            'expected_quantity' => 'decimal:3',
            'counted_quantity' => 'decimal:3',
        ];
    }
}
