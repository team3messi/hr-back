<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Base for paginated lists: `per_page` (default 15, max 100) plus filters. */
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

    public function optional(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    protected function filterRules(): array
    {
        return [];
    }
}
