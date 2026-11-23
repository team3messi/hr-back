<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** CO1 / CO4: HR assigns or unassigns users (assignees never do). */
final class AssigneesRequest extends LetterRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** User ids (accounts with an employee record). */
            'user_ids' => ['required', 'array', 'min:1', 'max:20'],
            'user_ids.*' => ['uuid', 'distinct:ignore_case'],
        ];
    }

    /** @return list<string> */
    public function userIds(): array
    {
        return array_values(array_unique(array_map(fn (mixed $id): string => OwnRecordGuard::canonical(is_string($id) ? $id : ''), (array) $this->input('user_ids', []))));
    }

    protected function allowed(CorrespondenceAccess $access, User $user, Correspondence $letter): bool
    {
        return $access->mayManage($user, $letter);
    }
}
