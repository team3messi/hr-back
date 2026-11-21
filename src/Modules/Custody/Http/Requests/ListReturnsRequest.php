<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Policies\CustodyPolicy;

/** Custody returns: custody.write_off or custody.view_all (authorized before validation). */
final class ListReturnsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(CustodyPolicy::LIST_RETURNS);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** pending_decision (damaged, not decided yet; oldest first) | decided */
            'status' => ['sometimes', Rule::in(['pending_decision', 'decided'])],
            /** good | damaged */
            'condition' => ['sometimes', Rule::enum(ReturnCondition::class)],
            /** The returning holder (personal custody). */
            'employee_id' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function statusFilter(): ?string
    {
        return $this->filled('status') ? $this->string('status')->toString() : null;
    }
}
