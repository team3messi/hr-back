<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\LeaveType;
use Modules\Organization\Models\Department;

require_once __DIR__.'/../Store/StoreHelpers.php';

/*
| Coverage part 2: submitting ON BEHALF of someone outside one's subtree is 403 (authorized before
| validation, so even an incomplete payload gets 403, never a 422 that would confirm the employee exists).
| Item requests: see StoreGapsTest.
*/

beforeEach(function () {
    $this->travelTo('2026-11-24 10:00:00');
    $this->s = stSetup();
    $this->outsider = Employee::factory()->inDepartment(Department::factory()->create())->create();
    $this->type = LeaveType::query()->firstOrFail();
});

dataset('on-behalf endpoints', [
    'leave' => fn () => ['/api/v1/leave-requests', ['leave_type_id' => test()->type->id, 'starts_on' => '2026-11-25']],
    'memo' => fn () => ['/api/v1/memos', ['type' => 'problem', 'subject' => 'x', 'body' => 'y']],
    'fingerprint correction' => fn () => ['/api/v1/attendance/corrections', ['date' => '2026-11-23', 'check_in' => '08:00', 'reason' => 'x']],
]);

it('refuses a department manager submitting for an employee outside their subtree', function (array $endpoint) {
    [$url, $payload] = $endpoint;
    Sanctum::actingAs($this->s['managerUser']);

    $this->postJson($url, [...$payload, 'employee_id' => $this->outsider->id])->assertForbidden();
    $this->postJson($url, ['employee_id' => $this->outsider->id])->assertForbidden(); // before validation
})->with('on-behalf endpoints');

it('refuses a plain employee submitting for a colleague or their own manager', function (array $endpoint) {
    [$url, $payload] = $endpoint;
    Sanctum::actingAs($this->s['user']);

    $colleague = Employee::factory()->inDepartment($this->s['department'])->create();
    $this->postJson($url, [...$payload, 'employee_id' => $colleague->id])->assertForbidden();
    $this->postJson($url, [...$payload, 'employee_id' => $this->s['manager']->id])->assertForbidden();
})->with('on-behalf endpoints');

it('refuses a sub-department manager submitting for the parent department\'s staff', function (array $endpoint) {
    [$url, $payload] = $endpoint;
    $sub = Department::factory()->create(['parent_id' => $this->s['department']->id]);
    $subManager = Employee::factory()->inDepartment($sub)->create();
    makeDepartmentManager($subManager, $sub);
    Sanctum::actingAs(userWithRoles(employee: $subManager));

    $this->postJson($url, [...$payload, 'employee_id' => $this->s['employee']->id])->assertForbidden();
})->with('on-behalf endpoints');
