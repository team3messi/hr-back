<?php

declare(strict_types=1);

namespace Modules\Training\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

/** Trainings (decisions T1–T8). */
final class TrainingServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
