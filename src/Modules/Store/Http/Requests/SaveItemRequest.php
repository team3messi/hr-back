<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreItem;

final class SaveItemRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return $this->userCan(Permission::StoreManageCatalog);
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
        ];
    }

    /** @return array<string, mixed> */
    public function itemAttributes(): array
    {
        $data = $this->validated();

        if (array_key_exists('min_stock', $data)) {
            $data['min_stock'] = $this->string('min_stock')->toString();
        }

        return $data;
    }
}
