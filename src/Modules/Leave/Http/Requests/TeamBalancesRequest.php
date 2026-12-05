<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class TeamBalancesRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows(LeaveBalancePolicy::VIEW_TEAM);
    }

    protected function filterRules(): array
    {
        return [
            /** Only this department and its sub-departments. */
            'department_id' => ['sometimes', 'uuid'],
            /** permanent | fixed_term | part_time | trainee: narrows the list (never widens the scope). */
            'employment_type' => ['sometimes', 'string', new KnownEmploymentType],
            /** Y-m-d; default today. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function departmentId(): ?string
    {
        return $this->has('department_id') ? $this->string('department_id')->toString() : null;
    }

    public function atDate(): CarbonImmutable
    {
        return $this->has('date') ? CarbonImmutable::parse($this->string('date')->toString()) : CarbonImmutable::today();
    }

    public function employmentType(): ?EmploymentType
    {
        return $this->has('employment_type') ? EmploymentType::tryFrom($this->string('employment_type')->toString()) : null;
    }
}
