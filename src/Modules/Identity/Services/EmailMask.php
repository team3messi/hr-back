<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/** Masks an email address for display: the first character of the local part, then `***@` and the domain (B1-2). */
final class EmailMask
{
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return '***';
        }

        return mb_substr($email, 0, 1).'***'.substr($email, $at);
    }
}
