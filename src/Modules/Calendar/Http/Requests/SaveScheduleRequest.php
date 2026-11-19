<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Services\ScheduleDayData;

/**
 * Create (POST) or update (PATCH) a work schedule. `days` is the whole set of hours for the version
 * effective from `effective_from`; omitted on PATCH = hours unchanged.
 */
final class SaveScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $schedule = $this->route('schedule');

        return $schedule instanceof WorkSchedule
            ? Gate::allows('update', $schedule)
            : Gate::allows('create', WorkSchedule::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $schedule = $this->route('schedule');
        $required = $schedule instanceof WorkSchedule ? 'sometimes' : 'required';

        return [
            'name_ar' => [$required, 'string', 'max:255', Rule::unique('work_schedules', 'name_ar')->ignore($schedule instanceof WorkSchedule ? $schedule->id : null)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            /** Y-m-d. The date the sent `days` apply from. Optional on create (default today); required on PATCH with `days`. */
            'effective_from' => [$schedule instanceof WorkSchedule ? 'required_with:days' : 'sometimes', 'date_format:Y-m-d'],
            'days' => ['sometimes', 'array', 'max:7'],
            /** Carbon weekday: 0 = Sunday ... 6 = Saturday. */
            'days.*.weekday' => ['required', 'integer', 'between:0,6', 'distinct'],
            /** Start time, HH:MM (24h). */
            'days.*.starts_at' => ['required', 'date_format:H:i'],
            /** End time, HH:MM (24h). Before the start time for a night shift. */
            'days.*.ends_at' => ['required', 'date_format:H:i'],
            /** Night shift: ends on the next calendar day (belongs to the day it starts). */
            'days.*.crosses_midnight' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->has('effective_from') && ! $this->has('days')) {
                    $validator->errors()->add('effective_from', __('calendar.effective_from_without_days'));
                }
            },
        ];
    }

    public function effectiveFrom(): ?CarbonImmutable
    {
        return $this->has('effective_from') ? CarbonImmutable::parse($this->string('effective_from')->toString()) : null;
    }

    /** @return array<string, mixed> Validated schedule attributes (without days). */
    public function scheduleAttributes(): array
    {
        return $this->safe()->only(['name_ar', 'name_en', 'is_active']);
    }

    /** @return list<ScheduleDayData>|null Null when `days` was not sent. */
    public function days(): ?array
    {
        if (! $this->has('days')) {
            return null;
        }

        $days = [];

        foreach (array_keys($this->array('days')) as $i) {
            $days[] = new ScheduleDayData(
                $this->integer("days.{$i}.weekday"),
                $this->string("days.{$i}.starts_at")->toString(),
                $this->string("days.{$i}.ends_at")->toString(),
                $this->boolean("days.{$i}.crosses_midnight"),
            );
        }

        return $days;
    }
}
