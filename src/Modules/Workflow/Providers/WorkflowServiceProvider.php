<?php

declare(strict_types=1);

namespace Modules\Workflow\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class WorkflowServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
