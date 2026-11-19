<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\ItemRequestLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Store\Services\Decimal;

/**
 * @property string $id
 * @property string $item_request_id
 * @property string $item_id
 * @property string $quantity_requested
 * @property string|null $quantity_approved lowered by Administration (K5), set on approval
 * @property string $quantity_handed_over
 * @property string|null $approval_note
 * @property-read StoreItem $item
 * @property-read ItemRequest $request
 */
#[Fillable(['item_request_id', 'item_id', 'quantity_requested', 'quantity_approved', 'quantity_handed_over', 'approval_note'])]
#[UseFactory(ItemRequestLineFactory::class)]
final class ItemRequestLine extends Model
{
    /** @use HasFactory<ItemRequestLineFactory> */
    use HasFactory;

    use HasUuids;

    /** Quantity still to hand over (approved, or requested before approval, minus handed over). */
    public function remaining(): string
    {
        return Decimal::sub($this->quantity_approved ?? $this->quantity_requested, $this->quantity_handed_over);
    }

    /** @return BelongsTo<StoreItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StoreItem::class, 'item_id')->withTrashed();
    }

    /** @return BelongsTo<ItemRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ItemRequest::class, 'item_request_id');
    }

    protected function casts(): array
    {
        return [
            'quantity_requested' => 'decimal:3',
            'quantity_approved' => 'decimal:3',
            'quantity_handed_over' => 'decimal:3',
        ];
    }
}
