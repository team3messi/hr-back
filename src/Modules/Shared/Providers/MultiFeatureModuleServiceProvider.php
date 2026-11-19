<?php

declare(strict_types=1);

namespace Modules\Shared\Providers;

use LogicException;
use Modules\Shared\Providers\Registrars\Registrar;

/**
 * For modules built by several workers in parallel: nothing in the provider needs editing per feature.
 * - API routes: every file in routes/*.php is mounted under /api/v1 (the module's routes.php loads them);
 * - each feature registers its commands / listeners in Providers/Registrars/*Registrar.php (implementing
 *   Modules\Shared\Providers\Registrars\Registrar); policies use #[UsePolicy] on the models.
 */
abstract class MultiFeatureModuleServiceProvider extends ModuleServiceProvider
{
    /** @var list<Registrar>|null */
    private ?array $registrars = null;

    public function register(): void
    {
        foreach ($this->registrars() as $registrar) {
            $registrar->register($this->app);
        }
    }

    public function boot(): void
    {
        parent::boot();

        foreach ($this->registrars() as $registrar) {
            $registrar->boot($this->app);
        }
    }

    /** @return list<Registrar> */
    private function registrars(): array
    {
        if ($this->registrars !== null) {
            return $this->registrars;
        }

        $this->registrars = [];
        $namespace = substr(static::class, 0, (int) strrpos(static::class, '\\')).'\\Registrars\\';

        foreach (glob($this->modulePath().'/Providers/Registrars/*Registrar.php') ?: [] as $file) {
            $class = $namespace.basename($file, '.php');

            if (! is_subclass_of($class, Registrar::class)) {
                throw new LogicException("{$class} must implement ".Registrar::class.'.');
            }

            $this->registrars[] = new $class;
        }

        return $this->registrars;
    }
}
