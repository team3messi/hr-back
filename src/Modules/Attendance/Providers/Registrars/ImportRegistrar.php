<?php

declare(strict_types=1);

namespace Modules\Attendance\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Services\Import\UnmatchedPunchAssigner;
use Modules\Employees\Models\Employee;

/**
 * Worker 4 (imports / unmatched punches). T8: when an employee gets a fingerprint ID on the profile (create or
 * update), the unmatched punches already recorded under that ID are applied to them, after the change commits.
 */
final class ImportRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Event::listen('eloquent.saved: '.Employee::class, function (Employee $employee): void {
            $fingerprintId = $employee->fingerprint_id;

            if ($fingerprintId === null || trim($fingerprintId) === '' || $employee->trashed()) {
                return;
            }

            if (! $employee->wasRecentlyCreated && ! $employee->wasChanged('fingerprint_id')) {
                return;
            }

            DB::afterCommit(fn () => app(UnmatchedPunchAssigner::class)->assign($employee, $fingerprintId));
        });
    }
}
