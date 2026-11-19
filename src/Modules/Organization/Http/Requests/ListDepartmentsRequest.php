<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ListDepartmentsRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Only active (true) or only inactive (false) departments. */
            'is_active' => ['sometimes', 'boolean'],
            /** Only the direct children of this department. */
            'parent_id' => ['sometimes', 'uuid'],
            /** Only top-level departments (no parent). */
            'root' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function activeFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }

    public function parentFilter(): ?string
    {
        return $this->filled('parent_id') ? $this->string('parent_id')->toString() : null;
    }
}
