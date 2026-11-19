<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Calendar\Services\ScheduleDayData;

/**
 * Create (POST) or update (PATCH) a work schedule. When `days` is sent it replaces the whole
 * set of days; omitted on PATCH = unchanged.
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
