<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListDelegationsRequest extends FormRequest
{
    use HasPagination;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'delegator_employee_id' => ['sometimes', 'uuid'],
            'delegate_employee_id' => ['sometimes', 'uuid'],
            /** Only delegations in force on this date (Y-m-d). */
            'active_on' => ['sometimes', 'date_format:Y-m-d'],
            /** Include revoked delegations (default false). */
            'include_revoked' => ['sometimes', 'boolean'],
            ...$this->paginationRules(),
        ];
    }

    /** @return array{delegator_employee_id: string|null, delegate_employee_id: string|null, active_on: CarbonInterface|null, include_revoked: bool} */
    public function filters(): array
    {
        return [
            'delegator_employee_id' => $this->filled('delegator_employee_id') ? $this->string('delegator_employee_id')->toString() : null,
            'delegate_employee_id' => $this->filled('delegate_employee_id') ? $this->string('delegate_employee_id')->toString() : null,
            'active_on' => $this->filled('active_on') ? $this->date('active_on', 'Y-m-d') : null,
            'include_revoked' => $this->boolean('include_revoked'),
        ];
    }
}
