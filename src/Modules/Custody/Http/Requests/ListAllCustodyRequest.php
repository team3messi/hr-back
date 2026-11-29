<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Policies\CustodyPolicy;

/** Every custody record: custody.view_all only (authorized before validation). */
final class ListAllCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(CustodyPolicy::LIST_ALL);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** open | returned | written_off | transferred | all (default) */
            'status' => ['sometimes', Rule::in([...array_column(CustodyStatus::cases(), 'value'), 'all'])],
            /** employee (personal) | department (shared) */
            'holder_type' => ['sometimes', Rule::enum(HolderType::class)],
            'employee_id' => ['sometimes', 'uuid'],
            'department_id' => ['sometimes', 'uuid'],
            'item_id' => ['sometimes', 'uuid'],
            /** 1: only open personal custody of employees who left (to be received back at clearance). */
            'clearance' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /** @return array{status: CustodyStatus|null, holder_type: HolderType|null, employee_id: string|null, department_id: string|null, item_id: string|null, clearance: bool} */
    public function filters(): array
    {
        $status = $this->string('status', 'all')->toString();
        $id = fn (string $key): ?string => $this->filled($key) ? $this->string($key)->toString() : null;

        return [
            'status' => $status === 'all' ? null : CustodyStatus::from($status),
            'holder_type' => $this->enum('holder_type', HolderType::class),
            'employee_id' => $id('employee_id'),
            'department_id' => $id('department_id'),
            'item_id' => $id('item_id'),
            'clearance' => $this->boolean('clearance'),
        ];
    }
}
