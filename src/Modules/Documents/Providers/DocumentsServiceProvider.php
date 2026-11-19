<?php

declare(strict_types=1);

namespace Modules\Documents\Providers;

use Modules\Shared\Providers\ModuleServiceProvider;

final class DocumentsServiceProvider extends ModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
