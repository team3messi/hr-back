<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreItem;

final class SaveItemRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        if (! $this->userCan(Permission::StoreManageCatalog)) {
            return false;
        }

        // V43: an opening quantity on a NEW item also needs a stock-in right (receipt or adjustment).
        if (! $this->route('item') instanceof StoreItem && $this->filled('initial_quantity')) {
            return $this->userCan(Permission::StoreReceiveStock) || $this->userCan(Permission::StoreAdjustStock);
        }

        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $item = $this->route('item');
        $required = $item instanceof StoreItem ? 'sometimes' : 'required';

        return [
            'category_id' => [$required, 'uuid', Rule::exists('store_categories', 'id')],
            'code' => ['sometimes', 'nullable', 'string', 'max:64', Rule::unique('store_items', 'code')->ignore($item instanceof StoreItem ? $item->id : null)],
            'name_ar' => [$required, 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            /** piece | box | pack | ream | set | kg | litre | metre (locked once the item has stock movements). */
            'unit' => [$required, Rule::enum(StoreUnit::class)],
            /** consumable | returnable (locked once the item has stock movements). */
            'kind' => [$required, Rule::enum(StoreItemKind::class)],
            /** Returnable items only; each unit tracked by serial number. */
            'track_serials' => ['sometimes', 'boolean'],
            'min_stock' => ['sometimes', self::QUANTITY],
            'is_active' => ['sometimes', 'boolean'],
            /** Updates only: confirms turning a consumable item with stock movements into a returnable one; what was handed out becomes custody. */
            'convert_to_custody' => ['sometimes', 'boolean'],
            /** V43, creation only: opening quantity (a receipt, or an adjustment in for HR). Omit or 0 for none. */
            'initial_quantity' => ['sometimes', 'nullable', self::QUANTITY],
            /** V43, creation only: one new serial per unit for serial-tracked items. */
            'initial_serial_numbers' => ['sometimes', 'array', 'max:500'],
            'initial_serial_numbers.*' => ['string', 'max:128', 'distinct'],
        ];
    }

    public function convertsToCustody(): bool
    {
        return $this->boolean('convert_to_custody');
    }

    /** @return array<string, mixed> */
    public function itemAttributes(): array
    {
        $data = Arr::except($this->validated(), ['initial_quantity', 'initial_serial_numbers', 'convert_to_custody']);

        if (array_key_exists('min_stock', $data)) {
            $data['min_stock'] = $this->string('min_stock')->toString();
        }

        return $data;
    }
}
