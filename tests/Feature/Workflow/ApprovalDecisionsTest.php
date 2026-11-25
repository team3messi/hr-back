<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Store\Actions\SubmitItemRequest;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Http\Controllers\ApprovalDecisionController;
use Modules\Workflow\Models\Delegation;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/../Store/StoreHelpers.php';

/*
| GET approvals/decisions: the decisions a user made, from the append-only approval events. Item requests
| (chain: department manager → Administration) are the fixture.
*/

beforeEach(function () {
    // Guard: registers the route only if the Workflow module has not (it does today).
    if (! Route::has('approvals.decisions')) {
        Route::prefix('api/v1')->middleware(['api', 'auth:sanctum', 'account.usable'])
            ->get('approvals/decisions', [ApprovalDecisionController::class, 'index'])->name('approvals.decisions');
        app('router')->getRoutes()->refreshNameLookups();
    }

    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $this->item = StoreItem::factory()->create();
});

function adRequest(Employee $employee): ItemRequest
{
    $user = User::query()->where('employee_id', $employee->id)->first() ?? userWithRoles(employee: $employee);

    return DB::transaction(fn () => app(SubmitItemRequest::class)->handle($user, $employee, null, [['item_id' => test()->item->id, 'quantity' => '1']], 'need'));
}

function adDecide(ItemRequest $request, $user, bool $approve = true, ?string $note = null): void
{
    $step = $request->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail();
    $approve ? app(ApprovalEngine::class)->approve($step, $user, $note) : app(ApprovalEngine::class)->reject($step, $user, $note ?? 'no');
}

it('lists my own decisions newest first, with the request, the employee and the note', function () {
    $first = adRequest($this->s['employee']);
    adDecide($first, $this->s['managerUser'], note: 'ok');
    $this->travel(1)->hours();
    $second = adRequest($this->s['employee']);
    adDecide($second, $this->s['managerUser'], approve: false, note: 'not needed');

    $this->actingAs($this->s['managerUser'])->getJson('/api/v1/approvals/decisions')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.decision', 'rejected')
        ->assertJsonPath('data.0.note', 'not needed')
        ->assertJsonPath('data.0.request.request_type', 'store_item')
        ->assertJsonPath('data.0.request.subject_id', $second->id)
        ->assertJsonPath('data.0.employee.id', $this->s['employee']->id)
        ->assertJsonPath('data.0.on_behalf_of', null)
        ->assertJsonPath('data.1.decision', 'approved')
        ->assertJsonPath('data.1.note', 'ok');

    // The requester made no decisions; Administration's log only has its own.
    $this->actingAs($this->s['user'])->getJson('/api/v1/approvals/decisions')->assertOk()->assertJsonCount(0, 'data');
    adDecide($first, $this->s['admin']);
    $this->actingAs($this->s['admin'])->getJson('/api/v1/approvals/decisions')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.request.subject_id', $first->id);
});

it('records a delegate\'s decision in the delegate\'s log, naming the manager they acted for', function () {
    $delegate = Employee::factory()->inDepartment($this->s['department'])->create();
    $delegateUser = userWithRoles(employee: $delegate);
    Delegation::query()->create([
        'delegator_employee_id' => $this->s['manager']->id, 'delegate_employee_id' => $delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);

    adDecide(adRequest($this->s['employee']), $delegateUser);

    $this->actingAs($delegateUser)->getJson('/api/v1/approvals/decisions')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.on_behalf_of.id', $this->s['manager']->id);
    $this->actingAs($this->s['managerUser'])->getJson('/api/v1/approvals/decisions')->assertOk()->assertJsonCount(0, 'data');
});

it('filters by request type, decision and inclusive date range', function () {
    adDecide(adRequest($this->s['employee']), $this->s['managerUser']);                       // 20 Nov, approved
    $this->travelTo('2026-11-22 10:00:00');
    adDecide(adRequest($this->s['employee']), $this->s['managerUser'], approve: false);       // 22 Nov, rejected
    $this->travelTo('2026-11-24 23:30:00');
    adDecide(adRequest($this->s['employee']), $this->s['managerUser']);                       // 24 Nov late, approved

    $get = fn (string $q) => $this->actingAs($this->s['managerUser'])->getJson('/api/v1/approvals/decisions?'.$q)->assertOk();

    $get('decision=approved')->assertJsonCount(2, 'data');
    $get('decision=rejected')->assertJsonCount(1, 'data');
    $get('request_type=store_item')->assertJsonCount(3, 'data');
    $get('request_type=leave')->assertJsonCount(0, 'data');
    $get('from=2026-11-21&to=2026-11-24')->assertJsonCount(2, 'data');
    $get('from=2026-11-22&to=2026-11-22')->assertJsonCount(1, 'data');
    $get('per_page=2')->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);

    $this->actingAs($this->s['managerUser'])->getJson('/api/v1/approvals/decisions?decision=submitted&from=2026-11-25&to=2026-11-01&request_type=x')
        ->assertUnprocessable()->assertJsonValidationErrors(['decision', 'to', 'request_type']);
});

it('shows another person\'s log only to requests.view_all holders and to managers above them', function () {
    // A sub-department whose manager decides; the parent manager may see that log, not the reverse.
    $sub = Department::factory()->create(['parent_id' => $this->s['department']->id]);
    $subManager = Employee::factory()->inDepartment($sub)->create();
    makeDepartmentManager($subManager, $sub);
    $subManagerUser = userWithRoles(employee: $subManager);
    adDecide(adRequest(Employee::factory()->inDepartment($sub)->create()), $subManagerUser, note: 'medical report missing');

    // The note (it may quote request details) only for the decider and requests.view_all holders.
    $this->actingAs($this->s['hr'])->getJson("/api/v1/approvals/decisions?user_id={$subManagerUser->id}")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.note', 'medical report missing');
    $this->actingAs($this->s['managerUser'])->getJson("/api/v1/approvals/decisions?employee_id={$subManager->id}")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.note', null);

    // The sub-manager (an HR-like decider) also decided about someone OUTSIDE the parent manager's subtree:
    // the parent manager sees that a decision exists, but not who it was about.
    // (here: the sub-manager also holds the Administration role, which decides org-wide).
    $subManagerUser->assignRole(Role::Hr->value);
    $outsider = Employee::factory()->inDepartment(Department::factory()->create())->create();
    $outsiderRequest = adRequest($outsider);
    $this->travel(1)->minutes();
    adDecide($outsiderRequest, $subManagerUser, note: 'outside');
    $subManagerUser->removeRole(Role::Hr->value);
    $subManagerUser->refresh();

    $rows = collect($this->actingAs($this->s['managerUser'])->getJson("/api/v1/approvals/decisions?employee_id={$subManager->id}")->assertOk()->json('data'));
    expect($rows)->toHaveCount(2)
        ->and($rows->firstWhere('request.subject_id', $outsiderRequest->id)['employee'])->toBeNull()
        ->and($rows->firstWhere('request.subject_id', $outsiderRequest->id)['note'])->toBeNull()
        ->and($rows->where('employee', '!=', null))->toHaveCount(1);
    $this->actingAs($this->s['hr'])->getJson("/api/v1/approvals/decisions?employee_id={$subManager->id}")->assertOk()
        ->assertJsonPath('data.0.employee.id', $outsider->id)->assertJsonPath('data.0.note', 'outside');
    $this->actingAs($subManagerUser)->getJson("/api/v1/approvals/decisions?user_id={$subManagerUser->id}")->assertOk()
        ->assertJsonPath('data.1.note', 'medical report missing');

    $this->actingAs($subManagerUser)->getJson("/api/v1/approvals/decisions?user_id={$this->s['managerUser']->id}")->assertForbidden();
    $this->actingAs($this->s['user'])->getJson("/api/v1/approvals/decisions?user_id={$subManagerUser->id}")->assertForbidden();
    $this->actingAs(userWithRoles([Role::Storekeeper]))->getJson("/api/v1/approvals/decisions?employee_id={$subManager->id}")->assertForbidden();

    // Unknown or malformed ids: 404, before any validation.
    $this->actingAs($this->s['hr'])->getJson('/api/v1/approvals/decisions?user_id=01a1f3cc-0000-7000-8000-000000000000')->assertNotFound();
    $this->actingAs($this->s['hr'])->getJson('/api/v1/approvals/decisions?employee_id=nope')->assertNotFound();
    auth()->forgetGuards();
    $this->app['auth']->forgetUser();
    $this->flushHeaders()->getJson('/api/v1/approvals/decisions')->assertUnauthorized();
});

it('keeps decisions about a soft-deleted employee in the log', function () {
    $leaver = Employee::factory()->inDepartment($this->s['department'])->create();
    adDecide(adRequest($leaver), $this->s['managerUser']);
    $leaver->delete();

    $this->actingAs($this->s['managerUser'])->getJson('/api/v1/approvals/decisions')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $leaver->id);
});

it('loads a page in a constant number of queries (no N+1)', function () {
    $delegate = Employee::factory()->inDepartment($this->s['department'])->create();
    $delegateUser = userWithRoles(employee: $delegate);
    Delegation::query()->create([
        'delegator_employee_id' => $this->s['manager']->id, 'delegate_employee_id' => $delegate->id,
        'starts_on' => '2026-11-19', 'ends_on' => '2026-11-25',
    ]);

    $count = function () use ($delegateUser): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($delegateUser)->getJson('/api/v1/approvals/decisions')->assertOk();

        return count(DB::getQueryLog());
    };

    adDecide(adRequest($this->s['employee']), $delegateUser);
    $one = $count();

    foreach (range(1, 4) as $i) {
        adDecide(adRequest(Employee::factory()->inDepartment($this->s['department'])->create()), $delegateUser);
    }

    expect($count())->toBe($one);
});
