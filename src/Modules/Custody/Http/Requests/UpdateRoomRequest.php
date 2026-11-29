<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Identity\Models\User;

/**
 * R1: HR edits any field. Not visible → 404; visible but not allowed → 403 (before validation).
 */
final class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $room = $this->route('room');

        if (! $user instanceof User || ! $room instanceof Room) {
            return false;
        }

        $access = app(RoomAccess::class);
        $access->ensureVisible($user, $room);

        return $access->mayManage($user);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $room = $this->route('room');

        return [
            /** HR only; refused while the room holds open custody. */
            'department_id' => ['sometimes', 'uuid'],
            /** HR only. */
            'name_ar' => ['sometimes', 'string', 'max:150'],
            /** HR only. */
            'name_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            /** HR only. */
            'code' => ['sometimes', 'nullable', 'string', 'max:32', Rule::unique('rooms', 'code')->ignore($room instanceof Room ? $room->id : null)],
            /** HR only. */
            'general' => ['sometimes', 'boolean'],
            /** HR only. */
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
