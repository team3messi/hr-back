<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class DepartmentTreeRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Only active (true) or only inactive (false) departments. A department whose parent is filtered out is not shown. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function activeFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
