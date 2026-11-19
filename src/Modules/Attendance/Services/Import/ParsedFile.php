<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

use Generator;

/**
 * A file being parsed: its format (known up front) and its data lines, read lazily one at a time so even a 5 MB
 * file never sits in memory. Each row is a ParsedPunch or an InvalidLine (1-based line numbers).
 */
final readonly class ParsedFile
{
    /** @param  Generator<int, ParsedPunch|InvalidLine>  $rows */
    public function __construct(public ImportFormat $format, public Generator $rows) {}
}
