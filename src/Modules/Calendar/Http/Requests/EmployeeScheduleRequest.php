<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Policies\EmployeeSchedulePolicy;

/** The employee themselves, their department manager (subtree) or schedules.view_all. */
final class EmployeeScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(EmployeeSchedulePolicy::ABILITY, [$this->route('employee')]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Y-m-d, default today. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function scheduleDate(): CarbonImmutable
    {
        return $this->has('date')
            ? CarbonImmutable::parse($this->string('date')->toString())
            : CarbonImmutable::today();
    }
}
