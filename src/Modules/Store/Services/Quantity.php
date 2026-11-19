<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use Illuminate\Validation\ValidationException;
use Modules\Store\Models\StoreItem;

/**
 * Store quantities are exact decimal strings (12,3), compared and added with bcmath. Counted units (piece, box,
 * pack, ream, set) take whole numbers only; kg, litre and metre up to 3 decimals (K4).
 */
final class Quantity
{
    /** Returns the normalized quantity ("2.500") or throws 422 on $field. */
    public static function valid(StoreItem $item, string $quantity, string $field = 'quantity', bool $allowZero = false): string
    {
        $quantity = trim($quantity);

        if (preg_match('/^\d{1,9}(\.\d{1,3})?$/', $quantity) !== 1) {
            throw ValidationException::withMessages([$field => __('store.quantity_invalid')]);
        }

        $normalized = Decimal::add($quantity, '0');

        if (! $item->unit->allowsFractions() && ! str_ends_with($normalized, '.000')) {
            throw ValidationException::withMessages([$field => __('store.quantity_whole', ['unit' => __('store.units.'.$item->unit->value)])]);
        }

        if (! $allowZero && Decimal::cmp($normalized, '0') <= 0) {
            throw ValidationException::withMessages([$field => __('store.quantity_positive')]);
        }

        return $normalized;
    }

    public static function isZero(string $quantity): bool
    {
        return Decimal::cmp($quantity, '0') === 0;
    }
}
