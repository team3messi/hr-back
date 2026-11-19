<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Quantity;

/**
 * Creates or updates a catalog item (K4). Serial tracking only for returnable items. Once an item has stock
 * movements its unit, kind and serial tracking can no longer change (they define the existing stock).
 */
final class SaveStoreItem
{
    private const array LOCKED_AFTER_MOVEMENTS = ['unit', 'kind', 'track_serials'];

    /** @param  array<string, mixed>  $attributes */
    public function handle(?StoreItem $item, array $attributes): StoreItem
    {
        $item ??= new StoreItem(['is_active' => true, 'track_serials' => false, 'min_stock' => '0']);
        $item->fill($attributes);

        $errors = [];

        if ($item->exists && $item->movements()->exists()) {
            foreach (self::LOCKED_AFTER_MOVEMENTS as $field) {
                if ($item->isDirty($field)) {
                    $errors[$field] = __('store.locked_after_movements');
                }
            }
        }

        if ($item->track_serials && $item->kind !== StoreItemKind::Returnable) {
            $errors['track_serials'] = __('store.serials_returnable_only');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($item->isDirty('min_stock')) {
            $item->min_stock = Quantity::valid($item, $item->min_stock, 'min_stock', allowZero: true);
        }

        $item->save();

        // Reload database defaults (current_stock 0, below_min_alerted false) and the casts.
        return $item->refresh()->load('category');
    }
}
