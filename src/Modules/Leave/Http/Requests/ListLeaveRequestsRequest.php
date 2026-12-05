<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Leave\Enums\LeaveRequestStatus;

final class ListLeaveRequestsRequest extends ListRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function filterRules(): array
    {
        return [
            'employee_id' => ['sometimes', 'uuid'],
            /** permanent | fixed_term | part_time | trainee: narrows the list (never widens the scope). */
            'employment_type' => ['sometimes', 'string', new KnownEmploymentType],
            /** The department and its sub-departments. */
            'department_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::enum(LeaveRequestStatus::class)],
            'leave_type_id' => ['sometimes', 'uuid'],
            /** Y-m-d: requests overlapping [from, to]. */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function optional(string $key): ?string
    {
        return $this->has($key) ? $this->string($key)->toString() : null;
    }

    public function statusFilter(): ?LeaveRequestStatus
    {
        return $this->has('status') ? $this->enum('status', LeaveRequestStatus::class) : null;
    }

    public function employmentType(): ?EmploymentType
    {
        return $this->has('employment_type') ? EmploymentType::tryFrom($this->string('employment_type')->toString()) : null;
    }
}
