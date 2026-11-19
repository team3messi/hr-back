<?php

declare(strict_types=1);

namespace Modules\Performance\Enums;

/** EV1: five levels in words, stored as 1–5. */
enum Grade: int
{
    case Weak = 1;
    case Acceptable = 2;
    case Good = 3;
    case VeryGood = 4;
    case Excellent = 5;

    /** The word in the current language (ضعيف … ممتاز). */
    public function label(): string
    {
        $label = __('performance.grades.'.$this->value);

        return is_string($label) ? $label : $this->name;
    }

    /** The grade of an average, rounded to the nearest whole grade (.5 up), M6. */
    public static function ofAverage(float $average): self
    {
        return self::from(max(1, min(5, (int) floor($average + 0.5))));
    }
}
