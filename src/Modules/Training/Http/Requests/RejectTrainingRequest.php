<?php

declare(strict_types=1);

namespace Modules\Training\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;

/** POST trainings/{id}/reject {reason} (T1: a reason is required). Who: TrainingPolicy::decide (in the controller). */
final class RejectTrainingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Shown to the employee. */
            'reason' => ['required', 'string', 'min:2', 'max:1000'],
        ];
    }

    public function reason(): string
    {
        return trim($this->string('reason')->toString());
    }
}
