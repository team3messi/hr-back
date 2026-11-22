<?php

declare(strict_types=1);

namespace Modules\Clearance\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

/** Clearance (Phase 11 group 2, worker 4): custody clearance (براءة ذمة) and the clearance certificate. */
final class ClearanceServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
