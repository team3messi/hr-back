<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

use Carbon\CarbonImmutable;

/** One valid punch read from an import file. */
final readonly class ParsedPunch
{
    public function __construct(
        public int $line,
        public string $fingerprintId,
        public CarbonImmutable $punchedAt,
        public string $text,
    ) {}
}
