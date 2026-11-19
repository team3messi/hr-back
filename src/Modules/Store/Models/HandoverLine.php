<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\HandoverLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a handover: an item and quantity, or ONE serial unit (unit_id, quantity 1). stock_movement_id is null
 * for transfers (no stock change, K8).
 *
 * @property string $id
 * @property string $handover_id
 * @property string $item_id
 * @property string|null $unit_id
 * @property string $quantity
 * @property string|null $stock_movement_id
 * @property-read Handover $handover
 * @property-read StoreItem $item
 * @property-read StoreItemUnit|null $unit
 */
#[Fillable(['handover_id', 'item_id', 'unit_id', 'quantity', 'stock_movement_id'])]
#[UseFactory(HandoverLineFactory::class)]
final class HandoverLine extends Model
{
    /** @use HasFactory<HandoverLineFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Handover, $this> */
    public function handover(): BelongsTo
    {
        return $this->belongsTo(Handover::class);
    }

    /** @return BelongsTo<StoreItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StoreItem::class, 'item_id')->withTrashed();
    }

    /** @return BelongsTo<StoreItemUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(StoreItemUnit::class, 'unit_id');
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }
}
