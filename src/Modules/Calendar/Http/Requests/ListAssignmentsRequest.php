<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;

final class ListAssignmentsRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', ScheduleAssignment::class);
    }

    protected function filterRules(): array
    {
        return [
            'scope' => ['sometimes', Rule::enum(AssignmentScope::class)],
            'department_id' => ['sometimes', 'uuid'],
            'employee_id' => ['sometimes', 'uuid'],
            'work_schedule_id' => ['sometimes', 'uuid'],
            /** Only assignments in effect on this date (Y-m-d). */
            'active_on' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function scopeFilter(): ?AssignmentScope
    {
        return $this->has('scope') ? $this->enum('scope', AssignmentScope::class) : null;
    }

    public function optionalString(string $key): ?string
    {
        return $this->has($key) ? $this->string($key)->toString() : null;
    }
}
