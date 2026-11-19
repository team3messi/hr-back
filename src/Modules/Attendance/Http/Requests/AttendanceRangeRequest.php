<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;
use Modules\Attendance\Policies\AttendanceViewPolicy;

/** An employee's attendance in a date range (max 93 days). Authorized (T6) before validation. */
final class AttendanceRangeRequest extends FormRequest
{
    public const int MAX_DAYS = 93;

    public function authorize(): bool
    {
        return Gate::allows(AttendanceViewPolicy::VIEW_EMPLOYEE, [$this->route('employee')]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Y-m-d */
            'from' => ['required', 'date_format:Y-m-d'],
            /** Y-m-d, on or after `from`; at most 93 days in total. */
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && $this->from()->diffInDays($this->to()) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('to', __('attendance_corrections.range_too_long', ['days' => self::MAX_DAYS]));
                }
            },
        ];
    }

    public function from(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('from')->toString());
    }

    public function to(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('to')->toString());
    }
}
