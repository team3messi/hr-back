<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Models\FaultReport;
use Modules\Store\Models\ItemRequest;

require_once dirname(__DIR__).'/Store/StoreHelpers.php';

/*
 * M-1 / A.18 (e2e 2026-11-24): the show endpoint of a request-like record answers 404 to a viewer who may not see it,
 * exactly like an unknown id; never a 403 that confirms the record exists. Built from factories.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->outsider = userWithRoles(employee: Employee::factory()->inDepartment(Department::factory()->create())->create());
});

function h404As(User $user): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($user->fresh());
}

it('answers 404 for another employee\'s item request, the same as an unknown id', function () {
    $request = ItemRequest::factory()->create();
    h404As($this->outsider);

    $this->getJson("/api/v1/item-requests/{$request->id}")->assertNotFound();
    $this->getJson('/api/v1/item-requests/'.str()->uuid7())->assertNotFound();
});

it('answers 404 for another employee\'s fault report', function () {
    $report = FaultReport::factory()->create();
    h404As($this->outsider);

    $this->getJson("/api/v1/fault-reports/{$report->id}")->assertNotFound();
});
