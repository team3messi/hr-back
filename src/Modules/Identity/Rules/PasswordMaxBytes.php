<?php

declare(strict_types=1);

namespace Modules\Identity\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * P-A04: bcrypt uses only the first 72 BYTES of a password and ignores the rest silently, so longer passwords are
 * refused (an Arabic letter takes 2 bytes in UTF-8: about 36 Arabic letters).
 */
final class PasswordMaxBytes implements ValidationRule
{
    public const int MAX_BYTES = 72;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::MAX_BYTES) {
            $fail(__('identity.password_too_long', ['bytes' => self::MAX_BYTES]));
        }
    }
}
