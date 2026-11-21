<?php

declare(strict_types=1);

namespace Modules\Identity\Enums;

/** H-01 / G-44: what a two-person request approves. */
enum PasswordResetRequestKind: string
{
    /** A password reset for an account without an email address. */
    case Reset = 'reset';
    /** A FIRST email for an account that has already logged in (then the G-41 confirmation of the new address). */
    case FirstEmail = 'first_email';
}
