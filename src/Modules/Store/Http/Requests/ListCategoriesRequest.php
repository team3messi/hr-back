<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

final class ListCategoriesRequest extends ListRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function filterRules(): array
    {
        return ['is_active' => ['sometimes', 'boolean']];
    }

    public function activeFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
