<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Store\Enums\StoreItemKind;

final class ListItemsRequest extends ListRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function filterRules(): array
    {
        return [
            'category_id' => ['sometimes', 'uuid'],
            'kind' => ['sometimes', Rule::enum(StoreItemKind::class)],
            'is_active' => ['sometimes', 'boolean'],
            /** Name or code. */
            'search' => ['sometimes', 'string', 'max:100'],
            /** store.view_all only: items below their minimum stock. */
            'below_min' => ['sometimes', 'boolean'],
        ];
    }
}
