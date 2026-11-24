<?php

declare(strict_types=1);

namespace Modules\HrImports\Enums;

/** The uploader's answer for a row: skip it, or (employees, an existing employee number) update that employee. */
enum HrImportChoice: string
{
    case Skip = 'skip';
    case Update = 'update';
}
