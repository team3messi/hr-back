<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Workflow\Models\ApprovalInstanceStep;

final class ApproveStepRequest extends FormRequest
{
    /** Authorization runs before validation: someone who may not decide gets 403, never a 422 about the body. */
    public function authorize(): bool
    {
        $step = $this->route('approvalStep');

        return $step instanceof ApprovalInstanceStep && Gate::allows('decide', $step);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** Optional approval note (D2). */
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->toString() : null;
    }
}
