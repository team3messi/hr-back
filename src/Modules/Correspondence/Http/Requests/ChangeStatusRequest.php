<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;

/** CO3: HR and the active assignees set in_progress / closed; only HR reopens a closed letter (in_progress). */
final class ChangeStatusRequest extends LetterRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** in_progress | closed (in_progress on a closed letter = reopen, HR only) */
            'status' => ['required', Rule::in([CorrespondenceStatus::InProgress->value, CorrespondenceStatus::Closed->value])],
        ];
    }

    public function target(): CorrespondenceStatus
    {
        return CorrespondenceStatus::from($this->string('status')->toString());
    }

    protected function allowed(CorrespondenceAccess $access, User $user, Correspondence $letter): bool
    {
        // Reopening is HR's (CO3); an assignee's attempt is a 403, before the state checks.
        if ($letter->isClosed()) {
            return $access->mayManage($user, $letter);
        }

        return $access->mayWork($user, $letter);
    }
}
