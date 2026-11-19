<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;

final class ReceiptRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return $this->userCan(Permission::StoreReceiveStock);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'item_id' => ['required', 'uuid', Rule::exists('store_items', 'id')->whereNull('deleted_at')],
            /** Decimal string or number; whole numbers for counted units. */
            'quantity' => ['required', self::QUANTITY],
            'supplier' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference_no' => ['sometimes', 'nullable', 'string', 'max:64'],
            /** Serial-tracked items: one new serial per unit (count = quantity). */
            'serial_numbers' => ['sometimes', 'array', 'max:500'],
            'serial_numbers.*' => ['string', 'max:128', 'distinct'],
        ];
    }
}
