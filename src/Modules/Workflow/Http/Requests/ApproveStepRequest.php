<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Workflow\Http\Requests\Concerns\AuthorizesStepDecision;

final class ApproveStepRequest extends FormRequest
{
    /** Authorization runs before validation: 404 for a hidden request, 403 for one you see but may not decide; never a 422. */
    use AuthorizesStepDecision;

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
