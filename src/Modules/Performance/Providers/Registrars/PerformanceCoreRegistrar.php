<?php

declare(strict_types=1);

namespace Modules\Performance\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Services\EvaluationProgressService;
use Modules\Shared\Providers\Registrars\Registrar;

/** Performance (slave1): the EvaluationProgress binding used by DepartmentReports. */
final class PerformanceCoreRegistrar implements Registrar
{
    public function register(Application $app): void
    {
        $app->bind(EvaluationProgress::class, EvaluationProgressService::class);
    }

    public function boot(Application $app): void {}
}
