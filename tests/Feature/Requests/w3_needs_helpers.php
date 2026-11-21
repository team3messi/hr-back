<?php

declare(strict_types=1);

/*
| Fixture for the administrative-need and workflow-notification tests (worker 3), on the REAL engine.
|
|   GM (top, manager: topManager)
|   └── IT (manager: manager)
|        └── employee, colleague
|   OPS (top, no manager): admin + hr (both hr role since Phase 9), deputy (deputy_ceo)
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

require_once __DIR__.'/../Calendar/w3_helpers.php';

if (! function_exists('w3NeedsWorld')) {
    function w3NeedsWorld(): stdClass
    {
        test()->seed(RolesAndPermissionsSeeder::class);
        test()->seed(LeaveSetupSeeder::class);

        $w = new stdClass;
        $w->gm = Department::factory()->create();
        $w->it = Department::factory()->childOf($w->gm)->create();
        $w->ops = Department::factory()->create();
        $w->topManager = w3ManagerOf($w->gm);
        $w->topManager->employee->update(['department_id' => $w->gm->id]);
        $w->manager = w3ManagerOf($w->it);
        $w->manager->employee->update(['department_id' => $w->it->id]);
        $w->employee = w3InDepartment(w3User(), $w->it);
        $w->colleague = w3InDepartment(w3User(), $w->it);
        $w->admin = w3InDepartment(w3User(Role::Hr), $w->ops);
        $w->hr = w3InDepartment(w3User(Role::Hr), $w->ops);
        $w->deputy = w3InDepartment(w3User(Role::DeputyCeo), $w->ops);

        return $w;
    }

    function w3InDepartment(User $user, Department $department): User
    {
        $user->employee->update(['department_id' => $department->id]);

        return $user->refresh();
    }

    /** @param  array<string, mixed>  $payload */
    function w3SubmitNeed(User $as, array $payload = []): AdministrativeNeed
    {
        w3ActingAs($as);
        $id = test()->postJson('/api/v1/administrative-needs', ['title' => 'طلب قرطاسية', 'description' => 'أقلام وأوراق', ...$payload])
            ->assertCreated()
            ->json('data.id');

        return AdministrativeNeed::query()->findOrFail($id);
    }

    function w3InstanceOf(AdministrativeNeed $need): ApprovalInstance
    {
        return ApprovalInstance::query()->where('subject_type', $need->getMorphClass())->where('subject_id', $need->id)->firstOrFail();
    }

    function w3PendingStep(AdministrativeNeed $need): ApprovalInstanceStep
    {
        return w3InstanceOf($need)->steps()->where('status', 'pending')->firstOrFail();
    }
}
