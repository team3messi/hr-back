<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListEvaluationsRequest extends FormRequest
{
    use HasPagination;

    /** Everyone may ask; the list only contains what EvaluationAccess allows. */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** mine = my own evaluations; to_evaluate = the forms I fill; all (default) = everything I may see. */
            'scope' => ['sometimes', Rule::in(['all', 'mine', 'to_evaluate'])],
            'cycle_id' => ['sometimes', 'uuid'],
            'department_id' => ['sometimes', 'uuid'],
            'employee_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::enum(EvaluationStatus::class)],
            'year' => ['sometimes', 'integer', 'between:2000,2100'],
            'month' => ['sometimes', 'integer', 'between:1,12'],
            ...$this->paginationRules(),
        ];
    }

    /** @return array{cycle_id: string|null, department_id: string|null, employee_id: string|null, status: EvaluationStatus|null, year: int|null, month: int|null} */
    public function filters(): array
    {
        return [
            'cycle_id' => $this->filled('cycle_id') ? $this->string('cycle_id')->toString() : null,
            'department_id' => $this->filled('department_id') ? $this->string('department_id')->toString() : null,
            'employee_id' => $this->filled('employee_id') ? $this->string('employee_id')->toString() : null,
            'status' => $this->filled('status') ? $this->enum('status', EvaluationStatus::class) : null,
            'year' => $this->filled('year') ? $this->integer('year') : null,
            'month' => $this->filled('month') ? $this->integer('month') : null,
        ];
    }

    public function scope(): string
    {
        return $this->filled('scope') ? $this->string('scope')->toString() : 'all';
    }
}
