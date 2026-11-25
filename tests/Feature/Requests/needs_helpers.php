<?php

declare(strict_types=1);

/*
| Fixture for the administrative-need and workflow-notification tests, on the REAL engine.
|
|   GM (top, manager: topManager)
|   └── IT (manager: manager)
|        └── employee, colleague
|   OPS (top, no manager): admin + hr (both hr role, V1), deputy (deputy_ceo)
|
| Seeds roles and the default chains (administrative_need: manager → hr).
*/

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;

require_once __DIR__.'/../Calendar/helpers.php';

if (! function_exists('needsWorld')) {
    function needsWorld(): stdClass
    {
        test()->seed(RolesAndPermissionsSeeder::class);
        test()->seed(LeaveSetupSeeder::class);

        $w = new stdClass;
        $w->gm = Department::factory()->create();
        $w->it = Department::factory()->childOf($w->gm)->create();
        $w->ops = Department::factory()->create();
        $w->topManager = managerUserOf($w->gm);
        $w->topManager->employee->update(['department_id' => $w->gm->id]);
        $w->manager = managerUserOf($w->it);
        $w->manager->employee->update(['department_id' => $w->it->id]);
        $w->employee = moveUserToDepartment(userWithRoleList(), $w->it);
        $w->colleague = moveUserToDepartment(userWithRoleList(), $w->it);
        $w->admin = moveUserToDepartment(userWithRoleList(Role::Hr), $w->ops);
        $w->hr = moveUserToDepartment(userWithRoleList(Role::Hr), $w->ops);
        $w->deputy = moveUserToDepartment(userWithRoleList(Role::DeputyCeo), $w->ops);

        return $w;
    }

    function moveUserToDepartment(User $user, Department $department): User
    {
        $user->employee->update(['department_id' => $department->id]);

        return $user->refresh();
    }

    /** @param  array<string, mixed>  $payload */
    function submitNeed(User $as, array $payload = []): AdministrativeNeed
    {
        actingAsUser($as);
        $id = test()->postJson('/api/v1/administrative-needs', ['title' => 'طلب قرطاسية', 'description' => 'أقلام وأوراق', ...$payload])
            ->assertCreated()
            ->json('data.id');

        return AdministrativeNeed::query()->findOrFail($id);
    }

    function approvalInstanceOfNeed(AdministrativeNeed $need): ApprovalInstance
    {
        return ApprovalInstance::query()->where('subject_type', $need->getMorphClass())->where('subject_id', $need->id)->firstOrFail();
    }

    function pendingNeedStep(AdministrativeNeed $need): ApprovalInstanceStep
    {
        return approvalInstanceOfNeed($need)->steps()->where('status', 'pending')->firstOrFail();
    }
}
