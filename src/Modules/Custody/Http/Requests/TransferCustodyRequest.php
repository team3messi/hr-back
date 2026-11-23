<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\HolderType;
use Modules\Identity\Enums\Permission;

/** The storekeeper transfers custody to another employee / department (custody.manage, K8). */
final class TransferCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::CustodyManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** employee | department */
            'to_type' => ['required_without:room_id', Rule::enum(HolderType::class)],
            'to_id' => ['required_without:room_id', 'uuid'],
            /** R9: an active room of the new holder department; alone, it moves department custody to another room of its department. */
            'room_id' => ['sometimes', 'nullable', 'uuid'],
            /** For a department: its follow-up person or manager (default: the follow-up person, else the manager). */
            'received_by_employee_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function toType(): ?HolderType
    {
        return $this->filled('to_type') ? HolderType::from($this->string('to_type')->toString()) : null;
    }

    public function toId(): ?string
    {
        return $this->filled('to_id') ? $this->string('to_id')->toString() : null;
    }

    public function roomId(): ?string
    {
        return $this->filled('room_id') ? $this->string('room_id')->toString() : null;
    }

    public function receivedBy(): ?string
    {
        return $this->filled('received_by_employee_id') ? $this->string('received_by_employee_id')->toString() : null;
    }

    public function notes(): ?string
    {
        return $this->filled('notes') ? $this->string('notes')->toString() : null;
    }
}
