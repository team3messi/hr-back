<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** The preview result of one workbook row; error and needs_choice block the confirm. */
enum StoreImportRowStatus: string
{
    case Ok = 'ok';
    case Skipped = 'skipped';
    case Error = 'error';
    case Warning = 'warning';
    case NeedsChoice = 'needs_choice';

    public function blocks(): bool
    {
        return $this === self::Error || $this === self::NeedsChoice;
    }
}
