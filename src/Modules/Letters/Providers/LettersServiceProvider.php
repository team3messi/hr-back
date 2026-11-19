<?php

declare(strict_types=1);

namespace Modules\Letters\Providers;

use Modules\Shared\Providers\MultiFeatureModuleServiceProvider;

/** Letters (Phase 7, worker 4): templates, the PDF renderer, thank-you letters and warnings. */
final class LettersServiceProvider extends MultiFeatureModuleServiceProvider
{
    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
