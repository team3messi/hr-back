<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Workflow\Models\ApprovalInstanceStep;

final class RejectStepRequest extends FormRequest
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
            /** Required rejection reason (D2); shown to the requester. */
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
