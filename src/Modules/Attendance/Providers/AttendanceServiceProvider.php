<?php

declare(strict_types=1);

namespace Modules\Attendance\Providers;

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Providers\Registrars\Registrar;
use Modules\Shared\Http\Middleware\EnsureDevicePushEnabled;
use Modules\Shared\Providers\ModuleServiceProvider;

/**
 * Several workers build this module in parallel, so nothing here needs editing per feature:
 * - API routes: every file in routes/*.php is mounted under /api/v1 (see routes.php);
 * - device push routes (ZKTeco ADMS, /iclock/...): routes/device-push.php is mounted at the ROOT (no /api/v1);
 * - each feature registers its commands / listeners in its own Providers/Registrars/*Registrar.php
 *   (a class implementing Registrar); policies use #[UsePolicy] on the models.
 */
final class AttendanceServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        foreach ($this->registrars() as $registrar) {
            $registrar->register($this->app);
        }
    }

    public function boot(): void
    {
        parent::boot();

        $devicePush = $this->modulePath().'/routes/device-push.php';

        if (! $this->app->routesAreCached() && is_file($devicePush)) {
            Route::middleware([EnsureDevicePushEnabled::class, 'throttle:600,1'])->group($devicePush);
        }

        foreach ($this->registrars() as $registrar) {
            $registrar->boot($this->app);
        }
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }

    /** @var list<Registrar>|null */
    private ?array $registrars = null;

    /**
     * Built once (register() and boot() share the same instances). A *Registrar.php file whose class doesn't implement
     * Registrar is a mistake (its listeners would silently never run), so it fails loudly.
     *
     * @return list<Registrar>
     */
    private function registrars(): array
    {
        if ($this->registrars !== null) {
            return $this->registrars;
        }

        $this->registrars = [];

        foreach (glob(__DIR__.'/Registrars/*Registrar.php') ?: [] as $file) {
            $class = 'Modules\\Attendance\\Providers\\Registrars\\'.basename($file, '.php');

            if ($class === Registrar::class) {
                continue;
            }

            if (! is_subclass_of($class, Registrar::class)) {
                throw new \LogicException("{$class} must implement ".Registrar::class.'.');
            }

            $this->registrars[] = new $class;
        }

        return $this->registrars;
    }
}
