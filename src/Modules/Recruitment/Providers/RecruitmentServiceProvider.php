<?php

declare(strict_types=1);

namespace Modules\Recruitment\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

/** Recruitment (Phase 11 group 3, worker 4): candidates, stages, notes, CV, conversion, purge. */
final class RecruitmentServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
