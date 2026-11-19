<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;
use Modules\Leave\Policies\LeaveRequestPolicy;

final class LeaveCalendarRequest extends FormRequest
{
    public const int MAX_DAYS = 93;

    public function authorize(): bool
    {
        return Gate::allows(LeaveRequestPolicy::CALENDAR);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            /** At most 93 days after `from`. */
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            /** The department and its sub-departments. */
            'department_id' => ['sometimes', 'uuid'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && $this->fromDate()->diffInDays($this->toDate()) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('to', __('leave.calendar_range', ['days' => self::MAX_DAYS]));
                }
            },
        ];
    }

    public function fromDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('from')->toString());
    }

    public function toDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('to')->toString());
    }

    public function departmentId(): ?string
    {
        return $this->has('department_id') ? $this->string('department_id')->toString() : null;
    }
}
