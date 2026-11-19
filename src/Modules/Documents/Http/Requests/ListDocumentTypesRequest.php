<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Modules\Documents\Models\DocumentType;

final class ListDocumentTypesRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', DocumentType::class);
    }

    protected function filterRules(): array
    {
        return [
            /** Only active (true) or inactive (false) types. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function isActiveFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
