<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;

/** CO4: HR and the active assignees comment (the CEO / Deputy read only). A closed letter is read-only. */
final class CommentRequest extends LetterRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['body' => ['required', 'string', 'max:5000']];
    }

    protected function allowed(CorrespondenceAccess $access, User $user, Correspondence $letter): bool
    {
        return $access->mayWork($user, $letter);
    }
}
