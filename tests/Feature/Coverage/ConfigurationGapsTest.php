<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\HrContentSeeder;
use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Enums\Role;
use Modules\Leave\Models\LeaveType;
use Modules\Performance\Models\EvaluationCriterion;

require_once __DIR__.'/../Employees/Support/helpers.php';
require_once __DIR__.'/../DepartmentReports/DepartmentReportsHelpers.php';

/*
| Coverage part 2: 403 / 404 / 422 on configuration endpoints (calendar deletes, leave-type entitlements,
| evaluation criteria) and the department-report refresh.
*/

const CG_MISSING = '01a1f3cc-0000-7000-8000-000000000000';

it('lets only schedules.manage delete holidays, schedules, assignments and overrides (403 / 404)', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $targets = [
        'holidays' => Holiday::factory()->create(),
        'schedules' => WorkSchedule::factory()->create(),
        'schedule-assignments' => ScheduleAssignment::factory()->create(),
        'schedule-overrides' => ScheduleOverride::factory()->create(),
    ];

    foreach ([userWithRoles(), userWithRoles([Role::DeputyCeo]), userWithRoles([Role::SystemAdmin], withEmployee: false)] as $refused) {
        Sanctum::actingAs($refused);

        foreach ($targets as $path => $model) {
            $this->deleteJson("/api/v1/{$path}/{$model->getKey()}")->assertForbidden();
        }
    }

    foreach ($targets as $model) {
        expect($model->fresh())->not->toBeNull();
    }

    Sanctum::actingAs(userWithRoles([Role::Hr]));

    foreach (array_keys($targets) as $path) {
        $this->deleteJson("/api/v1/{$path}/".CG_MISSING)->assertNotFound();
    }
});

it('guards the leave-type entitlement defaults: 403 without leave_types.manage, 404, 422', function () {
    $this->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class]);
    $type = LeaveType::query()->firstOrFail();
    $url = "/api/v1/leave-types/{$type->id}/entitlements";
    $valid = ['entitlements' => ['permanent' => ['is_eligible' => true, 'amount' => 20]]];

    foreach ([userWithRoles(), userWithRoles([Role::DeputyCeo])] as $refused) {
        Sanctum::actingAs($refused);
        $this->putJson($url, $valid)->assertForbidden();
    }

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    $this->putJson('/api/v1/leave-types/'.CG_MISSING.'/entitlements', $valid)->assertNotFound();
    $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('entitlements');
    $this->putJson($url, ['entitlements' => ['contractor' => ['amount' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('entitlements');
    $this->putJson($url, ['entitlements' => ['permanent' => ['is_eligible' => 'yes', 'amount' => -1, 'extra' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['entitlements.permanent', 'entitlements.permanent.is_eligible', 'entitlements.permanent.amount']);
    $this->putJson($url, ['entitlements' => ['fixed_term' => ['amount' => 1.234]]])->assertUnprocessable()->assertJsonValidationErrors('entitlements.fixed_term.amount');
});

it('guards evaluation-criteria updates: 403 without performance.manage, 404, 422', function () {
    $this->seed([RolesAndPermissionsSeeder::class, HrContentSeeder::class]);
    $criteria = EvaluationCriterion::query()->orderBy('position')->get();
    $url = "/api/v1/evaluation-criteria/{$criteria[0]->id}";

    foreach ([userWithRoles(), userWithRoles([Role::DeputyCeo])] as $refused) {
        Sanctum::actingAs($refused);
        $this->patchJson($url, ['name_en' => 'x'])->assertForbidden();
    }

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    $this->patchJson('/api/v1/evaluation-criteria/'.CG_MISSING, ['name_en' => 'x'])->assertNotFound();
    $this->patchJson($url, ['code' => 'Bad Code!', 'name_ar' => '', 'position' => 1001, 'is_active' => 'sure'])
        ->assertUnprocessable()->assertJsonValidationErrors(['code', 'name_ar', 'position', 'is_active']);
    $this->patchJson($url, ['code' => $criteria[1]->code])->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->patchJson($url, ['code' => $criteria[0]->code, 'name_en' => 'Attendance'])->assertOk(); // own code is fine
});

it('lets only the department\'s manager refresh its report: 403 for others, 404 for an unknown report', function () {
    $s = drSetup();
    $this->travelTo('2026-12-01 00:30:00');
    app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    $report = DepartmentReport::query()->sole();

    foreach ([$s['user'], $s['hr'], $s['admin']] as $refused) {
        Sanctum::actingAs($refused);
        $this->postJson("/api/v1/department-reports/{$report->id}/refresh")->assertForbidden();
    }

    Sanctum::actingAs($s['managerUser']);
    $this->postJson('/api/v1/department-reports/'.CG_MISSING.'/refresh')->assertNotFound();
    $this->postJson("/api/v1/department-reports/{$report->id}/refresh")->assertOk();
});
