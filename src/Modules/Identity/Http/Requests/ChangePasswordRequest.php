<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Actions\Login;
use Modules\Identity\Rules\PasswordMaxBytes;
use Symfony\Component\HttpFoundation\Response;

/**
 * G-14 (re-verification): a wrong `current_password` counts as a failed guess. After 5 per minute per account the
 * endpoint answers 429 until the minute passes, so a stolen access token is not an unlimited password oracle.
 */
final class ChangePasswordRequest extends FormRequest
{
    /** @return array<string, list<string|Password|PasswordMaxBytes>> */
    public function rules(): array
    {
        return [
            // bail: a non-string never reaches current_password (password_verify on an array is a TypeError, L-ARR1).
            'current_password' => ['bail', 'required', 'string', 'current_password:sanctum'],
            /** New password: 8+ characters, at least one letter and one number; must differ from the current one. */
            'password' => ['bail', 'required', 'string', 'confirmed', 'different:current_password', Password::defaults(), new PasswordMaxBytes],
        ];
    }

    protected function prepareForValidation(): void
    {
        $key = $this->throttleKey();

        if (RateLimiter::tooManyAttempts($key, Login::MAX_FAILED_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'current_password' => __('identity.login_throttled', ['seconds' => RateLimiter::availableIn($key)]),
            ])->status(Response::HTTP_TOO_MANY_REQUESTS);
        }
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($validator->errors()->has('current_password')) {
            RateLimiter::hit($this->throttleKey(), Login::DECAY_SECONDS);
        }

        parent::failedValidation($validator);
    }

    protected function passedValidation(): void
    {
        RateLimiter::clear($this->throttleKey());
    }

    private function throttleKey(): string
    {
        return 'change-password:'.($this->user()?->getAuthIdentifier() ?? Login::clientKey((string) $this->ip()));
    }
}
