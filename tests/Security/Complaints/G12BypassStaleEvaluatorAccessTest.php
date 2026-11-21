<?php

declare(strict_types=1);

/*
 * BYPASS PROBE G-12 / H-08 (slave1 re-verify). Asserts the SAFE behaviour; FAILS while the residual works.
 * Fix: ReassignEvaluator only accepts a manager up the tree or an active hr holder AT THE TIME of reassignment
 * (src/Modules/Performance/Actions/ReassignEvaluator.php:39-45). But view access is granted by the stored
 * evaluator_employee_id forever (src/Modules/Performance/Services/EvaluationAccess.php:44 and :107), never re-checked.
 * Scenario: HR reassigns Alice's form to an HR member (eligible); that member then loses hr (moved to a non-HR job).
 * They keep reading Alice's scores, comments and HR's response — the "lasting read access" of G-12.
 * Rule (H-08 / M2): visible only to the employee, their managers and HR. Safe: no view once no longer manager or HR.
 * (Verdict hint: residual / owner call — the same applies to an ex-manager who wrote the form.)
 */

use Illuminate\Support\Facades\DB;
use Modules\Performance\Actions\ReassignEvaluator;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Performance\Support\PerfWorld;

beforeEach(fn () => expect(DB::connection()->getDatabaseName())->toStartWith('hr_test'));

it('G-12 bypass: an HR evaluator who loses hr no longer sees the reassigned evaluation', function () {
    $this->travelTo('2026-12-01 09:00:00');
    $w = PerfWorld::build();
    $cycle = PerfWorld::open();
    $form = PerfWorld::formOf($w->alice, $cycle);

    app(ReassignEvaluator::class)->handle($form, $w->admin, PerfWorld::employee($w->hr));
    expect($form->refresh()->evaluator_employee_id)->toBe($w->hr->employee_id);

    $w->hr->syncRoles(['employee']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $former = $w->hr->fresh();

    expect(app(EvaluationAccess::class)->canView($former, $form->fresh()))->toBeFalse()
        ->and(app(EvaluationAccess::class)->visibleTo(EmployeeEvaluation::query(), $former)->whereKey($form->id)->exists())->toBeFalse();
});
