<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Workflow\Http\Requests\Concerns\AuthorizesStepDecision;

final class RejectStepRequest extends FormRequest
{
    /** Authorization runs before validation: 404 for a hidden request, 403 for one you see but may not decide; never a 422. */
    use AuthorizesStepDecision;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** Required rejection reason (D2); shown to the requester. */
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
