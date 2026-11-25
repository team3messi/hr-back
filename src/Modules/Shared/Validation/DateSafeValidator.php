<?php

declare(strict_types=1);

namespace Modules\Shared\Validation;

use DateTime;
use Illuminate\Validation\Validator;

/**
 * Laravel's validator with one hardening: a float is never a date. A JSON number beyond PHP's int range (e.g.
 * 99999999999999999999) arrives as a float, and the date comparison rules (before / after / *_or_equal, against
 * `today` or another field) passed it to Carbon, which threw a TypeError (500). It now simply fails the rule (422).
 */
final class DateSafeValidator extends Validator
{
    /**
     * A float value, or a float in the field it is compared with, fails the rule (Laravel would compare null and pass
     * `before`).
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  array<int, int|string>  $parameters
     * @param  string  $operator
     */
    protected function compareDates($attribute, $value, $parameters, $operator)
    {
        if (is_float($value) || is_float($this->getValue((string) $parameters[0]))) {
            return false;
        }

        return parent::compareDates($attribute, $value, $parameters, $operator);
    }

    /** @param  mixed  $value */
    protected function getDateTime($value)
    {
        return is_float($value) ? null : parent::getDateTime($value);
    }

    /**
     * @param  string  $format
     * @param  mixed  $value
     * @return DateTime|null
     */
    protected function getDateTimeWithOptionalFormat($format, $value)
    {
        return is_float($value) ? null : parent::getDateTimeWithOptionalFormat($format, $value);
    }
}
