<?php

declare(strict_types=1);

namespace Modules\Training\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Training\Enums\TrainingStatus;

/** GET trainings: any account (the list is scoped, T5); filters only narrow. */
final class ListTrainingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(TrainingStatus::class)],
            'employee_id' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function status(): ?TrainingStatus
    {
        return $this->enum('status', TrainingStatus::class);
    }

    public function employeeId(): ?string
    {
        return $this->filled('employee_id') ? $this->string('employee_id')->toString() : null;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 20);
    }
}
