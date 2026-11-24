<?php

declare(strict_types=1);

namespace Modules\Exports\Enums;

enum ExportFormat: string
{
    case Xlsx = 'xlsx';
    case Pdf = 'pdf';

    /** V31: the rows themselves, returned at once (lists and reports only; never queued, no file). */
    case Json = 'json';

    public function mimeType(): string
    {
        return match ($this) {
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::Pdf => 'application/pdf',
            self::Json => 'application/json',
        };
    }
}
