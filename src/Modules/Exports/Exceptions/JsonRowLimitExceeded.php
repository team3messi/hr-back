<?php

declare(strict_types=1);

namespace Modules\Exports\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * A JSON export with more rows than allowed (422 on `filters`). V31 amendment (owner, 2026-11-24): unlike other
 * refusals, it keeps its rate-limit slot: the rows were read before the limit was known.
 */
final class JsonRowLimitExceeded extends ValidationException {}
