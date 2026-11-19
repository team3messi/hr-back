<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;

final class AdjustmentRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return $this->userCan(Permission::StoreAdjustStock);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'item_id' => ['required', 'uuid', Rule::exists('store_items', 'id')->whereNull('deleted_at')],
            /** in = count found more, out = count found less. */
            'direction' => ['required', 'in:in,out'],
            'quantity' => ['required', self::QUANTITY],
            'reason' => ['required', 'string', 'max:2000'],
            /** direction in, serial-tracked items: the new serials. */
            'serial_numbers' => ['sometimes', 'array', 'max:500'],
            'serial_numbers.*' => ['string', 'max:128', 'distinct'],
            /** direction out, serial-tracked items: the missing units (they become written_off). */
            'unit_ids' => ['sometimes', 'array', 'max:500'],
            'unit_ids.*' => ['uuid', 'distinct'],
        ];
    }
}
