<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;

/** V38: open an inventory count of a room or of a department's room-less shared custody (`inventory.conduct`; 403 before validation). */
final class OpenInventoryCountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::InventoryConduct->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** An active room: its custody (counted even when empty). Exactly one of room_id / department_id. */
            'room_id' => ['required_without:department_id', 'prohibits:department_id', 'nullable', 'uuid', Rule::exists('rooms', 'id')->where('is_active', true)],
            /** A department: its room-less shared custody (422 when it holds none). */
            'department_id' => ['required_without:room_id', 'nullable', 'uuid', Rule::exists('departments', 'id')],
        ];
    }

    public function roomId(): ?string
    {
        return $this->filled('room_id') ? $this->string('room_id')->lower()->toString() : null;
    }

    public function departmentId(): ?string
    {
        return $this->filled('department_id') ? $this->string('department_id')->lower()->toString() : null;
    }
}
