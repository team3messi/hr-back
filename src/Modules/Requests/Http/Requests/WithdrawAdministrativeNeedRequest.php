<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;

final class WithdrawAdministrativeNeedRequest extends FormRequest
{
    public function authorize(): bool
    {
        $need = $this->route('administrativeNeed');
        $user = $this->user();

        if (! $need instanceof AdministrativeNeed || ! $user instanceof User) {
            return false;
        }

        // For the requester or submitter, a need that is no longer pending is a business error (422), not a 403.
        if ($need->status !== AdministrativeNeedStatus::Pending) {
            return $user->employee_id === $need->employee_id || $user->id === $need->submitted_by_user_id;
        }

        return Gate::allows('withdraw', $need);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Optional reason, shown in the timeline. */
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function reason(): ?string
    {
        return $this->filled('reason') ? $this->string('reason')->toString() : null;
    }
}
