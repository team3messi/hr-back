<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Modules\Store\Models\ItemRequest;

final class WithdrawItemRequestRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('itemRequest');

        return $request instanceof ItemRequest && Gate::allows('withdraw', $request);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'max:2000']];
    }
}
