<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Custody\Services\RoomAccess;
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
            /** A general room (meeting room, kitchen, reception): of the HR department, with a responsible. */
            'general' => ['sometimes', 'boolean'],
            /** Empty = the department's custody follower, else its head. A general room needs one (any active employee); otherwise an active employee of the room's department. */
            'responsible_employee_id' => ['sometimes', 'nullable', 'uuid'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
