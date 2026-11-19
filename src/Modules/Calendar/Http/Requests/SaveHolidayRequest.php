<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Models\Holiday;

/** Create (POST) or update (PATCH) a company-wide, full-day holiday (single day or range). */
final class SaveHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        $holiday = $this->route('holiday');

        return $holiday instanceof Holiday
            ? Gate::allows('update', $holiday)
            : Gate::allows('create', Holiday::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $required = $this->route('holiday') instanceof Holiday ? 'sometimes' : 'required';

        return [
            'name_ar' => [$required, 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Y-m-d */
            'starts_on' => [$required, 'date_format:Y-m-d'],
            /** Y-m-d, on or after starts_on. Defaults to starts_on (single day) on create, and follows starts_on when a single-day holiday is moved. */
            'ends_on' => ['sometimes', 'date_format:Y-m-d'],
            /** Recurs on the same day(s) every year from starts_on's year onward. The range can be at most 31 days (both ends included). */
            'repeats_yearly' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function holidayAttributes(): array
    {
        return $this->validated();
    }
}
