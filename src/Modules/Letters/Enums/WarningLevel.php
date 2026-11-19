<?php

declare(strict_types=1);

namespace Modules\Letters\Enums;

/** L2: the three levels HR may propose (no forced progression, #8). */
enum WarningLevel: string
{
    case Note = 'note';                  // لفت نظر
    case Warning = 'warning';            // إنذار
    case FinalWarning = 'final_warning'; // إنذار نهائي

    public function letterKind(): LetterKind
    {
        return match ($this) {
            self::Note => LetterKind::WarningNote,
            self::Warning => LetterKind::Warning,
            self::FinalWarning => LetterKind::FinalWarning,
        };
    }
}
