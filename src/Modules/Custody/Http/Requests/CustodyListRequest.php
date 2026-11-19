<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/** An employee's or a department's custody (route `employee` or `department`); authorized first. */
final class CustodyListRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');
        $department = $this->route('department');

        return match (true) {
            $employee instanceof Employee => Gate::allows(CustodyPolicy::VIEW_EMPLOYEE, [$employee]),
            $department instanceof Department => Gate::allows(CustodyPolicy::VIEW_DEPARTMENT, [$department]),
            default => false,
        };
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** open (default) | returned | written_off | transferred | all */
            'status' => ['sometimes', Rule::in([...array_column(CustodyStatus::cases(), 'value'), 'all'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function status(): ?CustodyStatus
    {
        $status = $this->string('status', CustodyStatus::Open->value)->toString();

        return $status === 'all' ? null : CustodyStatus::from($status);
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 50);
    }
}
