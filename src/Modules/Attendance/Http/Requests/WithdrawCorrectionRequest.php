<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Models\User;

final class WithdrawCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $correction = $this->route('correction');
        $user = $this->user();

        if (! $correction instanceof FingerprintCorrection || ! $user instanceof User) {
            return false;
        }

        // For the employee or submitter, a correction no longer pending is a business error (422), not a 403.
        if ($correction->status !== CorrectionStatus::Pending) {
            return $user->employee_id === $correction->employee_id || $user->id === $correction->submitted_by_user_id;
        }

        return Gate::allows('withdraw', $correction);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function reason(): ?string
    {
        return $this->filled('reason') ? $this->string('reason')->toString() : null;
    }
}
