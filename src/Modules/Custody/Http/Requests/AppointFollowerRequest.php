<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Employees\Models\Employee;

/** The department manager (subtree) or inventory.manage appoints the follow-up person (K7). */
final class AppointFollowerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(CustodyPolicy::APPOINT_FOLLOWER, [$this->route('department')]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** An active employee of this department. */
            'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ];
    }

    public function employee(): Employee
    {
        return Employee::query()->findOrFail($this->string('employee_id')->toString());
    }
}
