<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Any logged-in user. The range covers at most 366 days (both ends included). */
final class WorkingDaysRequest extends FormRequest
{
    public const int MAX_DAYS = 366;

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** First date, Y-m-d. */
            'from' => ['required', 'date_format:Y-m-d'],
            /** Last date (inclusive), Y-m-d. At most 366 days including `from`. */
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->from()->diffInDays($this->to()) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('to', __('calendar.range_too_long', ['days' => self::MAX_DAYS]));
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
