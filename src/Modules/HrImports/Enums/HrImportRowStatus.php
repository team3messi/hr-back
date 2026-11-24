<?php

declare(strict_types=1);

namespace Modules\HrImports\Enums;

/** A preview row: ok (will be applied), error (blocks the confirm until fixed or skipped), needs_choice, skipped. */
enum HrImportRowStatus: string
{
    case Ok = 'ok';
    case Error = 'error';
    case NeedsChoice = 'needs_choice';
    case Skipped = 'skipped';
}
