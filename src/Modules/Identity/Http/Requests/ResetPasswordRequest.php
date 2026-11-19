<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class ResetPasswordRequest extends FormRequest
{
    /** @return array<string, list<string|Password>> */
    public function rules(): array
    {
        return [
            /** The token from the emailed reset link. */
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            /** New password: 8+ characters, at least one letter and one number. */
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }
}
