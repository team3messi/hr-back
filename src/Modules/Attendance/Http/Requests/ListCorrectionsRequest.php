<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;

final class ListCorrectionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', FingerprintCorrection::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            /** pending | approved | rejected | cancelled */
            'status' => ['sometimes', Rule::enum(CorrectionStatus::class)],
            'employee_id' => ['sometimes', 'uuid'],
            /** 1 = only my own corrections. */
            'mine' => ['sometimes', 'boolean'],
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }

    public function status(): ?CorrectionStatus
    {
        return $this->enum('status', CorrectionStatus::class);
    }

    public function employeeId(): ?string
    {
        return $this->has('employee_id') ? $this->string('employee_id')->toString() : null;
    }

    public function mineOnly(): bool
    {
        return $this->boolean('mine');
    }
}
