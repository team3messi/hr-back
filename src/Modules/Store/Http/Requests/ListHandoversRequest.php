<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

final class ListHandoversRequest extends ListRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function filterRules(): array
    {
        return [
            /** An employee's handovers (K6: consumable usage history). */
            'employee_id' => ['sometimes', 'uuid'],
            'department_id' => ['sometimes', 'uuid'],
            'item_request_id' => ['sometimes', 'uuid'],
            'acknowledged' => ['sometimes', 'boolean'],
        ];
    }

    public function acknowledgedFilter(): ?bool
    {
        return $this->has('acknowledged') ? $this->boolean('acknowledged') : null;
    }
}
