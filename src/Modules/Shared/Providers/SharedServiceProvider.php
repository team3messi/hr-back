<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use Dedoc\Scramble\Scramble;
use Illuminate\Routing\Route;
use Modules\Shared\Console\DemoResetCommand;
use Modules\Shared\Console\ProductionCheckCommand;
use Modules\Shared\OpenApi\ConditionalResourceFields;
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
        // A key a multi-view resource may omit (when() / MissingValue in one of its returns) is documented as optional.
        Scramble::registerExtension(ConditionalResourceFields::class);
        // A route that answers several methods (apiResource update = PUT and PATCH) is documented under each of them.
        Scramble::configure()->resolveOperationMethodsUsing(
            fn (Route $route): array => array_values(array_diff(array_map('strtolower', $route->methods()), ['head'])),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([ProductionCheckCommand::class]); // H-22: run by the deploy before switching traffic
            $this->commands([DemoResetCommand::class]); // LOCAL ONLY: the demo organization and data from scratch
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }
}
