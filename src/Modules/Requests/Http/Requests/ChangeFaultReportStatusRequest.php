<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Requests\Enums\FaultStatus;

final class ChangeFaultReportStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('changeStatus', $this->route('faultReport'));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** in_progress | resolved | closed_not_fault (open → in_progress; open or in_progress → resolved / closed_not_fault). */
            'status' => ['required', Rule::enum(FaultStatus::class)->except([FaultStatus::Open])],
            /** Required for closed_not_fault (why it is not a fault). */
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    public function newStatus(): FaultStatus
    {
        return FaultStatus::from($this->string('status')->toString());
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->toString() : null;
    }
}
