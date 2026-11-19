<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;

final class WriteOffRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return $this->userCan(Permission::CustodyWriteOff);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'item_id' => ['required', 'uuid', Rule::exists('store_items', 'id')->whereNull('deleted_at')],
            'quantity' => ['required', self::QUANTITY],
            'reason' => ['required', 'string', 'max:2000'],
            /** Serial-tracked items: the units written off. */
            'unit_ids' => ['sometimes', 'array', 'max:500'],
            'unit_ids.*' => ['uuid', 'distinct'],
        ];
    }
}
