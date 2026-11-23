<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

/** A row that blocks the confirm (an error, or a choice still needed): code + params + the translated message. */
final readonly class ImportRowError
{
    /** @param  array<string, string|int>  $params */
    public function __construct(
        public string $sheet,
        public int $row,
        public string $code,
        public array $params,
        public string $message,
    ) {}
}
