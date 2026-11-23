<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;

/** CO1 / CO4: HR edits a letter's fields (only the sent ones); assignees never do. A closed letter is read-only. */
final class UpdateCorrespondenceRequest extends LetterRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'letter_date' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
            'counterparty' => ['sometimes', 'string', 'max:255'],
            'subject' => ['sometimes', 'string', 'max:500'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_confidential' => ['sometimes', 'boolean'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'external_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'in_reply_to_id' => ['sometimes', 'nullable', 'uuid'],
            /** The full list; it may only grow (concerns are never removed). */
            'concerns' => ['sometimes', 'array', 'max:50'],
            'concerns.*' => ['uuid', 'distinct:ignore_case', 'exists:employees,id'],
        ];
    }

    protected function allowed(CorrespondenceAccess $access, User $user, Correspondence $letter): bool
    {
        return $access->mayManage($user, $letter);
    }
}
