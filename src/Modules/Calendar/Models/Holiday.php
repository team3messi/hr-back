<?php

declare(strict_types=1);

namespace Modules\Calendar\Models;

use Database\Factories\HolidayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * Company-wide, full-day official holiday (single day or range). Entered manually by HR.
 * repeats_yearly: fixed-date holiday that recurs on the same day(s) every year.
 *
 * @property string $id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property bool $repeats_yearly
 */
#[Fillable(['name_ar', 'name_en', 'starts_on', 'ends_on', 'repeats_yearly'])]
#[UseFactory(HolidayFactory::class)]
final class Holiday extends Model
{
    use Auditable;

    /** @use HasFactory<HolidayFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'repeats_yearly' => 'boolean',
        ];
    }
}
