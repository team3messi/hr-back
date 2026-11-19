<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\FaultReport;

final class ListFaultReportsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', FaultReport::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            /** open | in_progress | resolved | closed_not_fault */
            'status' => ['sometimes', Rule::enum(FaultStatus::class)],
            /** Department recorded on the report. */
            'department_id' => ['sometimes', 'uuid'],
            /** 1 = only my own reports. */
            'mine' => ['sometimes', 'boolean'],
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }

    public function status(): ?FaultStatus
    {
        return $this->enum('status', FaultStatus::class);
    }

    public function departmentId(): ?string
    {
        return $this->has('department_id') ? $this->string('department_id')->toString() : null;
    }

    public function mineOnly(): bool
    {
        return $this->boolean('mine');
    }
}
