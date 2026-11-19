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
            'to_type' => ['required', Rule::enum(HolderType::class)],
            'to_id' => ['required', 'uuid'],
            /** For a department: its follow-up person or manager (default: the follow-up person, else the manager). */
            'received_by_employee_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function toType(): HolderType
    {
        return HolderType::from($this->string('to_type')->toString());
    }

    public function toId(): string
    {
        return $this->string('to_id')->toString();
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
