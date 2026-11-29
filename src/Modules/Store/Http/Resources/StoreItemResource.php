<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Enums\Permission;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Decimal;

/**
 * A catalog item. K4: users without store.view_all only get `availability` (available | out_of_stock), never the
 * quantities (current_stock / min_stock / below_min are then absent).
 *
 * @mixin StoreItem
 */
final class StoreItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $seesStock = $request->user()?->can(Permission::StoreViewAll->value) ?? false;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'description' => $this->description,
            'category' => $this->whenLoaded('category', fn (): array => ['id' => $this->category->id, 'name' => $this->category->name]),
            /** piece | box | pack | ream | set | kg | litre | metre */
            'unit' => $this->unit,
            /**
             * `unit` as text in the request's language (V28); a label, not a code.
             *
             * @var string
             */
            'unit_label' => __('store.units.'.$this->unit->value),
            /** consumable | returnable */
            'kind' => $this->kind,
            'track_serials' => $this->track_serials,
            'is_active' => $this->is_active,
            /** available | out_of_stock (everyone) */
            'availability' => Decimal::cmp($this->current_stock, '0') > 0 ? 'available' : 'out_of_stock',
            /** store.view_all only. Decimal string. */
            'current_stock' => $this->when($seesStock, fn (): string => Decimal::display($this->current_stock)),
            'min_stock' => $this->when($seesStock, fn (): string => Decimal::display($this->min_stock)),
            /** Handed over and not returned (المسلّم). Decimal string, store.view_all only. */
            'delivered_quantity' => $this->when($seesStock, fn (): string => Decimal::display($this->deliveredQuantity())),
            /** current_stock + delivered_quantity: everything the store owns (the available plus the delivered). */
            'total_quantity' => $this->when($seesStock, fn (): string => Decimal::display(Decimal::add($this->current_stock, $this->deliveredQuantity()))),
            'below_min' => $this->when($seesStock, fn (): bool => Decimal::cmp($this->current_stock, $this->min_stock) < 0),
        ];
    }
}
