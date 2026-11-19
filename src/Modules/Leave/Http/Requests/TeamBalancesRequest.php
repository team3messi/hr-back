<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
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
}
