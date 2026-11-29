<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Services\RoomAccess;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Identity\Models\User;

/** R1: HR creates a room (inventory.manage; authorized before validation). */
final class StoreRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && app(RoomAccess::class)->mayManage($user);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'department_id' => ['required', 'uuid'],
            'name_ar' => ['required', 'string', 'max:150'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'code' => ['sometimes', 'nullable', 'string', 'max:32', 'unique:rooms,code'],
            /** A general room (meeting room, kitchen, reception): of the HR department. */
            'general' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            /** Optional: the room's members, active employees (replaces the list; each employee has one room at most). */
            'member_ids' => ['sometimes', 'array', 'max:200'],
            'member_ids.*' => ['uuid', 'distinct:ignore_case', Rule::exists('employees', 'id')->where('status', EmployeeStatus::Active->value)],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
