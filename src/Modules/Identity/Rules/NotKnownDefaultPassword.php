<?php

declare(strict_types=1);

namespace Modules\Identity\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Shared\Console\ProductionCheckCommand;

/**
 * RC-05: a new password is never one of the known default / guessable passwords that `hr:production-check` refuses
 * (ProductionCheckCommand::KNOWN_DEFAULT_PASSWORDS), compared case-insensitively, so a user can't choose one and make
 * the next production check fail. Part of Password::defaults() (change / first-login, reset).
 */
final class NotKnownDefaultPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $candidate = mb_strtolower(trim($value));

        foreach (ProductionCheckCommand::KNOWN_DEFAULT_PASSWORDS as $known) {
            if ($candidate === mb_strtolower($known)) {
                $fail(__('identity.password_known_default'));

                return;
            }
        }
    }
}
