<?php

declare(strict_types=1);

namespace HR\Shared\Infrastructure\Providers;

use HR\Shared\Domain\Ports\Clock;
use HR\Shared\Infrastructure\Clock\SystemClock;
use Illuminate\Support\ServiceProvider;

/**
 * Binds the Shared kernel ports to their adapters.
 */
final class SharedServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        Clock::class => SystemClock::class,
    ];
}
