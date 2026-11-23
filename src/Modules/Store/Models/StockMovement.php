<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;

/**
 * Append-only stock ledger row (a database trigger rejects UPDATE/DELETE/TRUNCATE). Written only by StockLedger.
 *
 * @property string $id
 * @property string $item_id
 * @property StockMovementType $type
 * @property int $direction
 * @property string $quantity
 * @property string $balance_after
 * @property Carbon $occurred_at
 * @property string|null $actor_user_id
 * @property string|null $item_request_id
 * @property string|null $handover_id
 * @property string|null $custody_record_id
 * @property string|null $inventory_count_id
 * @property string|null $unit_id
 * @property string|null $reason
 * @property string|null $supplier
 * @property string|null $reference_no
 * @property string|null $store_import_id the workbook import it came from
 * @property Carbon|null $occurred_on imported movements: the file's date (recorded on the import day)
 * @property-read StoreItem $item
 */
#[Fillable([
    'item_id', 'type', 'direction', 'quantity', 'balance_after', 'occurred_at', 'actor_user_id', 'item_request_id',
    'handover_id', 'custody_record_id', 'inventory_count_id', 'unit_id', 'reason', 'supplier', 'reference_no',
    'store_import_id', 'occurred_on',
])]
#[UseFactory(StockMovementFactory::class)]
final class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use HasFactory;

    use HasUuids;

    protected static function booted(): void
    {
        self::updating(fn (): never => throw new LogicException('stock_movements is append-only.'));
        self::deleting(fn (): never => throw new LogicException('stock_movements is append-only.'));
    }

    /** @return BelongsTo<StoreItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StoreItem::class, 'item_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    protected function casts(): array
    {
        return [
            'type' => StockMovementType::class,
            'direction' => 'integer',
            'quantity' => 'decimal:3',
            'occurred_on' => 'date',
            'balance_after' => 'decimal:3',
            'occurred_at' => 'datetime',
        ];
    }
}
