<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CountStatus;

/** Counts visible to the user (filtered by ListInventoryCounts). */
final class ListCountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(CountStatus::class)],
            'department_id' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function status(): ?CountStatus
    {
        return $this->enum('status', CountStatus::class);
    }

    public function departmentId(): ?string
    {
        return $this->has('department_id') ? $this->string('department_id')->toString() : null;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
