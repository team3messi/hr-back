<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CountFrequency;
use Modules\Custody\Models\InventoryCountSchedule;
use Modules\Custody\Models\Room;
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
            /** R7: one room's count (its department is taken from the room; department_id is then ignored). */
            'room_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('rooms', 'id')],
            /** Null = every department that holds shared custody; a department schedule opens one count per room. */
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
        $attributes = $this->safe()->only(['room_id', 'department_id', 'frequency', 'next_due_on', 'is_active']);
        $roomId = $attributes['room_id'] ?? null;

        if (is_string($roomId)) {
            $attributes['department_id'] = Room::query()->whereKey($roomId)->value('department_id');
        }

        return $attributes;
    }
}
