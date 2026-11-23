<?php

declare(strict_types=1);

namespace Database\Seeders\Concerns;

use RuntimeException;

/**
 * Demo seeders never run in production (owner, 2026-11-23): the seeder throws before writing anything, whether it is
 * run by `db:seed --class` or called from another seeder. `hr:production-check` fails on any Demo*Seeder that doesn't
 * use this trait (it reads the source, never runs the seeder).
 */
trait RefusesProduction
{
    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function __invoke(array $parameters = []): mixed
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo seeders never run in production.');
        }

        return parent::__invoke($parameters);
    }
}
