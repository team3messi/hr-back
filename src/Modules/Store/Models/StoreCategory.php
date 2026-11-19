<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\StoreCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * @property string $id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property bool $is_active
 */
#[Fillable(['name_ar', 'name_en', 'is_active'])]
#[UseFactory(StoreCategoryFactory::class)]
final class StoreCategory extends Model
{
    use Auditable;

    /** @use HasFactory<StoreCategoryFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    /** @return HasMany<StoreItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StoreItem::class, 'category_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
