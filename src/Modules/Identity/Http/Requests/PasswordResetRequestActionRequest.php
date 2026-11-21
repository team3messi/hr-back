<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\PasswordResetApproval;

/** approve | reject | cancel. Invisible (incl. about yourself) → 404; visible but not yours to act on → 403. */
final class PasswordResetRequestActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $reset = $this->route('passwordResetRequest');

        if (! $user instanceof User || ! $reset instanceof PasswordResetRequest) {
            return false;
        }

        abort_unless(PasswordResetApproval::maySee($user, $reset), 404);

        return match ($this->action()) {
            'cancel' => $reset->requested_by_user_id === $user->id,
            default => PasswordResetApproval::mayDecide($user, $reset),
        };
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return match ($this->action()) {
            'reject' => ['note' => ['required', 'string', 'max:2000']],
            'approve' => ['note' => ['sometimes', 'nullable', 'string', 'max:2000']],
            default => [],
        };
    }

    private function action(): string
    {
        return (string) str($this->route()?->getName() ?? '')->afterLast('.');
    }
}
