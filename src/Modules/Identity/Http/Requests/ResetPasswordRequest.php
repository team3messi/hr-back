<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Modules\Identity\Rules\PasswordMaxBytes;

final class ResetPasswordRequest extends FormRequest
{
    /** G-24: accounts store their email lower-cased; a reset for `CEO@x` is the reset of `ceo@x`. */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }

    /** @return array<string, list<string|Password|PasswordMaxBytes>> */
    public function rules(): array
    {
        return [
            /** The token from the emailed reset link. */
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            /** New password: 8+ characters, at least one letter and one number. */
            'password' => ['required', 'string', 'confirmed', Password::defaults(), new PasswordMaxBytes],
        ];
    }
}
