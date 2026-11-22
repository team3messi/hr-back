<?php

declare(strict_types=1);

namespace Modules\Requests\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

/**
 * Security audit P-A06: a keyset cursor (submitted_at, id) must decode to exactly those keys, with a date-time and a
 * UUID. Anything else is a 422 here, never an "invalid input syntax" 500 from PostgreSQL.
 */
final readonly class KeysetCursor implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $cursor = is_string($value) ? Cursor::fromEncoded($value) : null;

        if (! $cursor instanceof Cursor || ! self::validParameters($cursor->toArray())) {
            $fail(__('requests.invalid_cursor'));
        }
    }

    /** @param  array<array-key, mixed>  $parameters */
    private static function validParameters(array $parameters): bool
    {
        unset($parameters['_pointsToNextItems']);

        if (array_keys($parameters) !== ['submitted_at', 'id'] && array_keys($parameters) !== ['id', 'submitted_at']) {
            return false;
        }

        $at = $parameters['submitted_at'];
        $m = [];

        if (! is_string($at) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})[ T]([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?([+-]\d{2}(:?\d{2})?|Z)?\z/', $at, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return is_string($parameters['id']) && Str::isUuid($parameters['id']);
    }
}
