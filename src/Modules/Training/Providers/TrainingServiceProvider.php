<?php

declare(strict_types=1);

namespace Modules\Training\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

/** Phase 11 group 3: trainings (PHASE_11_PLAN §0.5 T1–T8). */
final class TrainingServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
