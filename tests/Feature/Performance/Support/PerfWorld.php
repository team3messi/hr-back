<?php

declare(strict_types=1);

namespace Tests\Feature\Performance\Support;

use Database\Seeders\HrContentSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Performance\Actions\OpenEvaluationForms;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\EvaluationCriterion;
use Modules\Performance\Models\PerformanceCycle;

/**
 * Performance fixture (month evaluated: November 2026; forms open 1 Dec):
 *
 *   GM (top, manager $gmManager)
 *   └── IT (manager $itManager): $alice, $bob
 *   OPS (top, no manager): $carol
 *   $hr (hr, in OPS), $admin (hr role without an employee record: Administration & HR, Phase 9), $ceo (ceo, in GM),
 *   $auditor (deputy_ceo, in OPS, hired 20 Nov 2026 so it has no evaluation forms: performance.monitor only)
 */
final class PerfWorld
{
    public Department $gm;

    public Department $it;

    public Department $ops;

    public User $gmManager;

    public User $itManager;

    public User $alice;

    public User $bob;

    public User $carol;

    public User $hr;

    public User $admin;

    public User $ceo;

    public User $auditor;

    public static function build(): self
    {
        Artisan::call('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => HrContentSeeder::class, '--force' => true]);

        $w = new self;
        $w->gm = Department::factory()->create(['code' => 'GM']);
        $w->it = Department::factory()->childOf($w->gm)->create(['code' => 'IT']);
        $w->ops = Department::factory()->create(['code' => 'OPS']);

        $w->gmManager = self::user($w->gm);
        $w->itManager = self::user($w->it);
        $w->alice = self::user($w->it);
        $w->bob = self::user($w->it);
        $w->carol = self::user($w->ops);
        $w->hr = self::user($w->ops, ['hr']);
        $w->ceo = self::user($w->gm, ['ceo']);
        $w->gm->update(['manager_employee_id' => $w->gmManager->employee_id]);
        $w->it->update(['manager_employee_id' => $w->itManager->employee_id]);

        $w->admin = tap(User::factory()->create(['name' => 'Admin']))->assignRole('hr');
        // The Deputy CEO seat needs an employee record (V20); hired after the 15th of every evaluated month: no forms.
        $w->auditor = self::user($w->ops, ['deputy_ceo'], ['hire_date' => '2026-11-20']);

        return $w;
    }

    public static function user(Department $department, array $roles = [], array $employee = []): User
    {
        $record = Employee::factory()->inDepartment($department)->create(['hire_date' => '2025-01-01', ...$employee]);

        return tap(User::factory()->forEmployee($record)->create())->assignRole(['employee', ...$roles])->refresh();
    }

    public static function cycle(int $year = 2026, int $month = 11): PerformanceCycle
    {
        return PerformanceCycle::query()->create([
            'year' => $year,
            'month' => $month,
            'opened_at' => null,
            'deadline_on' => '2026-12-03',
            'escalation_on' => '2026-12-05',
            'criteria_snapshot' => null,
        ]);
    }

    public static function open(?PerformanceCycle $cycle = null): PerformanceCycle
    {
        $cycle ??= self::cycle();
        app(OpenEvaluationForms::class)->handle($cycle);

        return $cycle->refresh();
    }

    public static function formOf(User $user, PerformanceCycle $cycle): EmployeeEvaluation
    {
        return EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->where('employee_id', $user->employee_id)->firstOrFail();
    }

    /** @return array<string, Grade> every criterion of the cycle graded $grade */
    public static function grades(PerformanceCycle $cycle, Grade $grade): array
    {
        return array_fill_keys($cycle->criterionIds(), $grade);
    }

    public static function criterion(string $code): EvaluationCriterion
    {
        return EvaluationCriterion::query()->where('code', $code)->firstOrFail();
    }

    public static function employee(User $user): Employee
    {
        return $user->employee ?? throw new LogicException('No employee record.');
    }
}
