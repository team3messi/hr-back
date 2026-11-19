<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Base for paginated list endpoints: `per_page` (default 15, max 100) plus endpoint filters. */
abstract class ListRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            ...$this->filterRules(),
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    protected function filterRules(): array
    {
        return [];
    }
}
