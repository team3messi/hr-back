<?php

declare(strict_types=1);

namespace Modules\Exports\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListExportsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
