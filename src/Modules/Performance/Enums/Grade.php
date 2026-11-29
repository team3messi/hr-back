<?php

declare(strict_types=1);

namespace Modules\Performance\Enums;

/**
 * V46: a grade per criterion out of 10, stored as 1–10 (it was five word levels stored as 1–5, EV1; old grades were
 * doubled). The word is the pair a grade belongs to: 1–2 weak, 3–4 acceptable, 5–6 good, 7–8 very good, 9–10 excellent.
 * The five old names stay as constants (the old grade × 2), for the code that grades "a typical" level.
 */
enum Grade: int
{
    case One = 1;
    case Two = 2;
    case Three = 3;
    case Four = 4;
    case Five = 5;
    case Six = 6;
    case Seven = 7;
    case Eight = 8;
    case Nine = 9;
    case Ten = 10;

    public const self Weak = self::Two;

    public const self Acceptable = self::Four;

    public const self Good = self::Six;

    public const self VeryGood = self::Eight;

    public const self Excellent = self::Ten;

    /** The best grade. */
    public const int MAX = 10;

    /** The word in the current language (ضعيف … ممتاز) of the pair this grade belongs to. */
    public function label(): string
    {
        $label = __('performance.grades.'.(int) ceil($this->value / 2));

        return is_string($label) ? $label : $this->name;
    }

    /** The grade of an average, rounded to the nearest whole grade (.5 up), M6. */
    public static function ofAverage(float $average): self
    {
        return self::from(max(1, min(self::MAX, (int) floor($average + 0.5))));
    }
}
