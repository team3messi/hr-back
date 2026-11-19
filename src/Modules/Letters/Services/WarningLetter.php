<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

use Modules\Letters\Contracts\RenderedLetter;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Models\Warning;

/** The frozen letter of an approved warning (body stored at approval), titled with its level. */
final class WarningLetter
{
    public static function rendered(Warning $warning): RenderedLetter
    {
        $level = $warning->proposed_level ?? WarningLevel::Warning;
        $title = __('letters.levels.'.$level->value, [], 'ar');

        return new RenderedLetter($level->letterKind(), null, is_string($title) ? $title : $level->value, $warning->body ?? '');
    }
}
