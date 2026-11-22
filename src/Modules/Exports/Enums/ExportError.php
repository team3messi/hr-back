<?php

declare(strict_types=1);

namespace Modules\Exports\Enums;

/** Why an export failed (`exports.error_code`). */
enum ExportError: string
{
    /** M-12: the requester may no longer open the list (or the account is inactive) when the job runs. */
    case Forbidden = 'forbidden';
    /** The list now refuses the stored filters. */
    case InvalidFilters = 'invalid_filters';
    /** Q5(b): more than 50,000 rows. */
    case RowLimitExceeded = 'row_limit_exceeded';
    /** Lead decision: still `running` 30 minutes after it started (the worker died); frees the 2-running slot. */
    case Timeout = 'timeout';
    case Internal = 'internal';
}
