<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Actions\Login;
use Symfony\Component\HttpFoundation\Response;

/**
 * V49: change my own email. The current password is required and a wrong one counts as a failed guess, sharing the
 * budget of change-password (5 per minute per account, then 429).
 */
final class ChangeMyEmailRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:255'],
            // bail: a non-string never reaches current_password (L-ARR1).
            'current_password' => ['bail', 'required', 'string', 'current_password:sanctum'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]); // G-24: one spelling per address
        }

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

    private function throttleKey(): string
    {
        return 'change-password:'.($this->user()?->getAuthIdentifier() ?? Login::clientKey((string) $this->ip()));
    }
}
