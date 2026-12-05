<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Organization\Models\Department;

/** One day for a department subtree. Unknown or malformed department ids answer 403 (authorized first). */
final class DepartmentDayRequest extends FormRequest
{
    public const int MAX_RANGE_DAYS = 93;

    public const string LATE = 'late';

    /** Day statuses plus `late`. */
    public const array STATUSES = ['present', 'absent', 'incomplete', 'on_leave', 'holiday', 'weekend', 'not_scheduled', self::LATE];

    public function authorize(): bool
    {
        $department = $this->department();

        return $department instanceof Department && Gate::allows(AttendanceViewPolicy::VIEW_DEPARTMENT, [$department]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'department_id' => ['required', 'uuid'],
            /** Y-m-d, default today. */
            'date' => ['sometimes', 'date_format:Y-m-d', 'prohibits:from,to'],
            /** F4: a date range (Y-m-d, both ends included, at most 93 days) instead of one date. */
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            /** F4: one employee of the department subtree (never widens the scope). */
            'employee_id' => ['sometimes', 'uuid'],
            /** permanent | fixed_term | part_time | trainee: narrows the list (never widens the scope). */
            'employment_type' => ['sometimes', 'string', new KnownEmploymentType],
            /** A day status (present | absent | incomplete | on_leave | holiday | weekend | not_scheduled) or `late` (late minutes > 0): only the people with such a day; in the range form, only those days. */
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $range = $this->range();

            if ($range !== null && $range[0]->diffInDays($range[1]) + 1 > self::MAX_RANGE_DAYS) {
                $validator->errors()->add('to', __('attendance.range_too_long', ['days' => self::MAX_RANGE_DAYS]));
            }
        }];
    }

    /**
     * F4: the requested range, or null for the single-date form.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function range(): ?array
    {
        $from = $this->query('from');
        $to = $this->query('to');

        if (! is_string($from) || ! is_string($to)
            || ! CarbonImmutable::hasFormat($from, 'Y-m-d') || ! CarbonImmutable::hasFormat($to, 'Y-m-d')) {
            return null;
        }

        return [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->startOfDay()];
    }

    public function employeeId(): ?string
    {
        $id = $this->query('employee_id');

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    public function department(): ?Department
    {
        $id = $this->query('department_id');

        return is_string($id) && Str::isUuid($id) ? Department::query()->find($id) : null;
    }

    public function day(): CarbonImmutable
    {
        return $this->has('date') ? CarbonImmutable::parse($this->string('date')->toString()) : CarbonImmutable::today();
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 50);
    }

    public function employmentType(): ?EmploymentType
    {
        return $this->has('employment_type') ? EmploymentType::tryFrom($this->string('employment_type')->toString()) : null;
    }

    public function dayStatus(): ?string
    {
        return $this->has('status') ? $this->string('status')->toString() : null;
    }
}
