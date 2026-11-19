<?php

declare(strict_types=1);

namespace Modules\Shared\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A system setting changed. Dispatched after the surrounding transaction commits (immediately when there is
 * none), AFTER the settings cache is cleared, so listeners always read the new value (e.g. Leave refunds
 * days that became weekend days, E4).
 */
final readonly class SettingChanged
{
    use Dispatchable;

    public function __construct(
        public string $key,
        public mixed $old,
        public mixed $new,
    ) {}
}
