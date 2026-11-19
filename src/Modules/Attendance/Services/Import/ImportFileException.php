<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

use RuntimeException;

/** The file as a whole can't be imported (empty, unknown format, missing CSV header). `messageKey` is a lang key. */
final class ImportFileException extends RuntimeException
{
    public function __construct(public readonly string $messageKey)
    {
        parent::__construct($messageKey);
    }
}
