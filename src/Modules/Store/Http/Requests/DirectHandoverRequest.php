<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\Handover;

final class DirectHandoverRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Handover::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** employee | department */
            'recipient_type' => ['required', Rule::enum(RecipientType::class)],
            /** The employee, or the department (shared custody). */
            'recipient_id' => ['required', 'uuid'],
            /** Department handovers: who receives (default: the follow-up person, else the manager). */
            'received_by_employee_id' => ['sometimes', 'nullable', 'uuid'],
            /** Department handovers: an active room of that department to place the custody in (R4-1). */
            'room_id' => ['sometimes', 'nullable', 'uuid'],
            /** Required: why there is no request (e.g. new-hire kit). */
            'reason' => ['required', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.item_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', self::QUANTITY],
            'lines.*.unit_ids' => ['sometimes', 'array'],
            'lines.*.unit_ids.*' => ['uuid', 'distinct'],
        ];
    }

    public function roomId(): ?string
    {
        return $this->filled('room_id') ? $this->string('room_id')->toString() : null;
    }

    /** @return list<array{item_id: string, quantity: string, unit_ids: list<string>}> */
    public function lines(): array
    {
        $lines = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $lines[] = [
                'item_id' => $this->string("lines.{$i}.item_id")->toString(),
                'quantity' => $this->string("lines.{$i}.quantity")->toString(),
                'unit_ids' => $this->strings("lines.{$i}.unit_ids"),
            ];
        }

        return $lines;
    }
}
