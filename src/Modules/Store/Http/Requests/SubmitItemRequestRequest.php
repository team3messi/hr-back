<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Store\Models\ItemRequest;

final class SubmitItemRequestRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $id = $this->input('employee_id', $user->employee_id);

        if (! is_string($id)) {
            return false;
        }

        // An unknown id is refused like a forbidden one (403), so ids cannot be probed.
        $employee = Str::isUuid($id) ? Employee::query()->find($id) : null;

        return $employee instanceof Employee && Gate::allows('submitFor', [ItemRequest::class, $employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Default: oneself. A manager may submit a personal request for staff of their subtree (on behalf). */
            'employee_id' => ['sometimes', 'bail', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            /** Shared custody (K1): only the department's manager or its follow-up person, for themselves. */
            'for_department_id' => ['sometimes', 'nullable', 'bail', 'uuid', Rule::exists('departments', 'id')],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.item_id' => ['required', 'uuid'],
            /** Whole numbers for counted units (piece, box...), up to 3 decimals for kg / litre / metre. */
            'lines.*.quantity' => ['required', self::QUANTITY],
        ];
    }

    public function employeeId(): ?string
    {
        $user = $this->user();

        return $this->filled('employee_id') ? $this->string('employee_id')->toString() : ($user instanceof User ? $user->employee_id : null);
    }

    /** @return list<array{item_id: string, quantity: string}> */
    public function lines(): array
    {
        $lines = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $lines[] = ['item_id' => $this->string("lines.{$i}.item_id")->toString(), 'quantity' => $this->string("lines.{$i}.quantity")->toString()];
        }

        return $lines;
    }
}
