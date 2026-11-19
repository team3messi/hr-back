<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

/** A line of an import file that could not be read; `reason` is a key of lang/{ar,en}/attendance_import.php `invalid`. */
final readonly class InvalidLine
{
    public function __construct(public int $line, public string $reason) {}
}
