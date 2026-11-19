<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

/** Plain text typed by a user → the safe letter HTML stored on a case (escaped; newlines → <br>). */
final class LetterText
{
    public static function toHtml(string $plain): string
    {
        return nl2br(e($plain), false);
    }
}
