<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\StoreItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Services\Decimal;

/**
 * A catalog item (K4). current_stock is a cached balance changed ONLY by StockLedger, together with a stock movement
 * under a row lock; a database CHECK keeps it ≥ 0 (ST2). Quantities are decimal strings (12,3).
 *
 * @property string $id
 * @property string $category_id
 * @property string|null $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property string|null $description
 * @property StoreUnit $unit
 * @property StoreItemKind $kind
 * @property bool $track_serials
 * @property string $min_stock
 * @property string $current_stock
 * @property bool $below_min_alerted
 * @property bool $is_active
 * @property-read string|null $delivered_quantity set by scopeWithDelivered()
 * @property-read StoreCategory $category
 */
#[Fillable(['category_id', 'code', 'name_ar', 'name_en', 'description', 'unit', 'kind', 'track_serials', 'min_stock', 'is_active'])]
#[UseFactory(StoreItemFactory::class)]
final class StoreItem extends Model
{
    use Auditable;

    /** @use HasFactory<StoreItemFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;
    use SoftDeletes;

    /**
     * Adds `delivered_quantity` to the rows: what was handed over and not returned (handover − return movements,
     * a decimal string). One subquery, so a list needs no extra query per item.
     *
     * @param  Builder<StoreItem>  $query
     */
    public function scopeWithDelivered(Builder $query): void
    {
        $query->select('store_items.*')->addSelect(['delivered_quantity' => StockMovement::query()
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN quantity ELSE -quantity END), 0)', [StockMovementType::Handover->value])
            ->whereColumn('stock_movements.item_id', 'store_items.id')
            ->whereIn('type', [StockMovementType::Handover->value, StockMovementType::Return->value])]);
    }

    /** Delivered (المسلّم): handed over and not returned. Uses the scope's value when loaded, else asks the ledger. */
    public function deliveredQuantity(): string
    {
        $loaded = $this->getAttributes()['delivered_quantity'] ?? null;

        if ($loaded === null) {
            $loaded = (string) ($this->movements()
                ->whereIn('type', [StockMovementType::Handover->value, StockMovementType::Return->value])
                ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN quantity ELSE -quantity END), 0) AS total', [StockMovementType::Handover->value])
                ->value('total') ?? '0');
        }

        return Decimal::cmp((string) $loaded, '0') < 0 ? '0' : (string) $loaded;
    }

    public function isReturnable(): bool
    {
        return $this->kind === StoreItemKind::Returnable;
    }

    /** @return BelongsTo<StoreCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(StoreCategory::class, 'category_id');
    }

    /** @return HasMany<StoreItemUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(StoreItemUnit::class, 'item_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'item_id');
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        // Stock changes are recorded by the stock ledger itself.
        return ['current_stock', 'below_min_alerted'];
    }

    protected function casts(): array
    {
        return [
            'unit' => StoreUnit::class,
            'kind' => StoreItemKind::class,
            'track_serials' => 'boolean',
            'min_stock' => 'decimal:3',
            'current_stock' => 'decimal:3',
            'below_min_alerted' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
