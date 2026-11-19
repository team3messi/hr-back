<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\StoreItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;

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
