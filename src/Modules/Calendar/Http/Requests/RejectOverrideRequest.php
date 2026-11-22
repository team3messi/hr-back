<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The rights are checked in the action (after "is anything pending?": 422 first). */
final class RejectOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** Why it is rejected (shown to the requester in the audit trail). */
            'note' => ['required', 'string', 'max:1000'],
        ];
    }
}
