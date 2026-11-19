<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CountFrequency;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Identity\Enums\Permission;

/** Administration creates (POST) or updates (PATCH) a count schedule (inventory.manage, K7). */
final class SaveCountScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::InventoryManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $required = $this->route('schedule') instanceof InventoryCountSchedule ? 'sometimes' : 'required';

        return [
            /** Null = every department that holds shared custody. */
            'department_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('departments', 'id')],
            /** monthly | quarterly | semiannual | annual */
            'frequency' => [$required, Rule::enum(CountFrequency::class)],
            /** Y-m-d: the next count date. */
            'next_due_on' => [$required, 'date_format:Y-m-d'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function attributesToSave(): array
    {
        return $this->safe()->only(['department_id', 'frequency', 'next_due_on', 'is_active']);
    }
}
