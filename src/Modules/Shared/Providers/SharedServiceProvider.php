<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Dedoc\Scramble\Scramble;
use Modules\Shared\Console\ProductionCheckCommand;
use Modules\Shared\OpenApi\ModuleTags;
use Modules\Shared\OpenApi\UnionDiscriminators;
use Modules\Shared\Services\Settings;

final class SharedServiceProvider extends ModuleServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        Settings::class => Settings::class,
    ];

    public function boot(): void
    {
        parent::boot();

        // A1: one OpenAPI tag per operation, the module's name.
        Scramble::resolveTagsUsing(ModuleTags::for(...));
        // A1: collapse early-return unions, add the `view` discriminator to multi-view resources.
        Scramble::afterOpenApiGenerated(new UnionDiscriminators);

        if ($this->app->runningInConsole()) {
            $this->commands([ProductionCheckCommand::class]); // H-22: run by the deploy before switching traffic
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
