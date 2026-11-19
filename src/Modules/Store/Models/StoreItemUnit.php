<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\StoreItemUnitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Shared\Concerns\Auditable;
use Modules\Store\Enums\StoreUnitStatus;

/**
 * One serial-numbered unit of a serial-tracked item (K4). Its status follows the stock movements (StockLedger).
 *
 * @property string $id
 * @property string $item_id
 * @property string $serial_number
 * @property StoreUnitStatus $status
 * @property string|null $notes
 * @property-read StoreItem $item
 */
#[Fillable(['item_id', 'serial_number', 'status', 'notes'])]
#[UseFactory(StoreItemUnitFactory::class)]
final class StoreItemUnit extends Model
{
    use Auditable;

    /** @use HasFactory<StoreItemUnitFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<StoreItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StoreItem::class, 'item_id')->withTrashed();
    }

    protected function casts(): array
    {
        return ['status' => StoreUnitStatus::class];
    }
}
