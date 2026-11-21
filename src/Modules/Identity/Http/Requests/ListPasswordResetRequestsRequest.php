<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\User;

/** Any active user: the action scopes the rows (executives: all; others: their own requests). */
final class ListPasswordResetRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->is_active;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(PasswordResetRequestStatus::class)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function status(): ?PasswordResetRequestStatus
    {
        return $this->enum('status', PasswordResetRequestStatus::class);
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
