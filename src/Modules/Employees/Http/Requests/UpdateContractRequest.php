<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Contract;
use Modules\Employees\Rules\KnownEmploymentType;

final class UpdateContractRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return $this->route('contract') instanceof Contract && Gate::allows('update', $this->route('contract'));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'type' => ['sometimes', 'required', 'string', KnownEmploymentType::assignable($this->currentContractType())],
            'starts_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
            /** Required for fixed_term and trainee. Checked against the resulting type and start date. */
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            /** F6: salary in IQD, up to 2 decimals (numeric(12,2)); null clears it. Never on one's own contract. */
            'salary' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            /**
             * Replaces the signed file (PDF, JPG or PNG, max 10 MB). Files need multipart/form-data:
             * send POST with `_method=PATCH`.
             */
            'file' => ['sometimes', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }

    /** The contract's own type may be sent back even when it was cancelled since. */
    private function currentContractType(): ?string
    {
        $contract = $this->route('contract');

        return $contract instanceof Contract ? $contract->type->value : null;
    }
}
