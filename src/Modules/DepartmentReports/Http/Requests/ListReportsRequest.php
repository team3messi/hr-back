<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ListReportsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'cycle_id' => ['sometimes', 'uuid'],
            'department_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', 'in:draft,submitted'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function optional(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
