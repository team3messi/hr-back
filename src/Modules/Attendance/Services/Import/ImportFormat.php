<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

/** Supported attendance file formats (T8). */
enum ImportFormat: string
{
    /** ZKTeco's standard attendance log export: tab-separated `PIN, Y-m-d H:i:s, status, verify, workcode, ...`. */
    case Attlog = 'attlog';
    /** Simple CSV with the header `fingerprint_id,punched_at` (Y-m-d H:i:s). */
    case Csv = 'csv';
}
