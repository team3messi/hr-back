<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Policies\LeaveBalancePolicy;
use Modules\Leave\Services\LeaveSpec;

/**
 * Base of quote and submit: who the leave is for (employee_id, default self) and what is asked for.
 * Allowed for the employee, their department manager (on behalf, D4) and leave.record_any_date (HR).
 */
abstract class LeaveSpecRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $id = $this->input('employee_id', $user->employee_id);

        if (! is_string($id)) {
            return false;
        }

        // An invalid or unknown employee_id is reported by validation (422), not as 403.
        $employee = Str::isUuid($id) ? Employee::query()->find($id) : null;

        return $employee === null || Gate::allows(LeaveBalancePolicy::QUOTE, [$employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Default: the logged-in user's own employee record. Others: their department manager or leave.record_any_date. */
            'employee_id' => ['sometimes', 'bail', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            'leave_type_id' => ['required', 'bail', 'uuid', Rule::exists('leave_types', 'id')],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            /** Omit for a single date, hourly leave, half days and fixed-length calendar-day types (computed). */
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            /** full (default), first_half or second_half (half-day types, single date). */
            'day_part' => ['sometimes', Rule::in([DayPart::Full->value, DayPart::FirstHalf->value, DayPart::SecondHalf->value])],
            /** HH:MM, hourly leave only, inside the shift, on the type's step (15 minutes). */
            'starts_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'ends_at' => ['sometimes', 'nullable', 'date_format:H:i'],
        ];
    }

    public function employeeId(): ?string
    {
        $user = $this->user();

        return $this->has('employee_id')
            ? $this->string('employee_id')->toString()
            : ($user instanceof User ? $user->employee_id : null);
    }

    public function spec(): LeaveSpec
    {
        return new LeaveSpec(
            startsOn: CarbonImmutable::parse($this->string('starts_on')->toString()),
            endsOn: $this->filled('ends_on') ? CarbonImmutable::parse($this->string('ends_on')->toString()) : null,
            part: $this->has('day_part') ? DayPart::from($this->string('day_part')->toString()) : DayPart::Full,
            startsAt: $this->filled('starts_at') ? $this->string('starts_at')->toString() : null,
            endsAt: $this->filled('ends_at') ? $this->string('ends_at')->toString() : null,
        );
    }
}
