<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\Room;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CustodyFixtures.php';

/*
| Rooms S1 (docs/ROOMS_PLAN.md R1, R2, R3, R8, R11): CRUD, the responsible rules, the effective responsible, the room's
| contents view. The auditor's specs (tests/Security/Rooms) cover the access matrix; these cover the rest.
*/

function rtAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

beforeEach(function () {
    $this->w = w3CustodyWorld();
    $this->hrd = Department::factory()->create();
    $this->hrd->forceFill(['is_admin_hr' => true])->save();
    rtAs($this->w->hr);
    $this->room = (string) $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'غرفة البرمجة 1', 'name_en' => 'Dev 1', 'code' => 'IT-R1'])
        ->assertCreated()
        ->assertJsonPath('data.general', false)
        ->assertJsonPath('data.responsible', null)
        ->assertJsonPath('data.abilities', ['update' => true, 'set_responsible' => true])
        ->json('data.id');
});

it('validates rooms on their final state: department, code, responsible of the department, general rules', function () {
    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'x', 'code' => 'IT-R1'])->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->postJson('/api/v1/rooms', ['department_id' => (string) str()->uuid7(), 'name_ar' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('department_id');
    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'x', 'responsible_employee_id' => $this->w->admin->employee_id])
        ->assertUnprocessable()->assertJsonValidationErrors('responsible_employee_id');

    // HR turns the room into a general one: refused outside the HR department, and without a responsible.
    $this->patchJson("/api/v1/rooms/{$this->room}", ['general' => true])->assertUnprocessable()->assertJsonValidationErrors('general');
    $this->patchJson("/api/v1/rooms/{$this->room}", ['department_id' => $this->hrd->id, 'general' => true])->assertUnprocessable()->assertJsonValidationErrors('responsible_employee_id');
    $this->patchJson('/api/v1/rooms/'.strtoupper($this->room), ['department_id' => strtoupper($this->hrd->id), 'general' => true, 'responsible_employee_id' => $this->w->employee->employee_id, 'name_en' => 'Kitchen'])
        ->assertOk()->assertJsonPath('data.general', true)->assertJsonPath('data.department_id', $this->hrd->id)
        ->assertJsonPath('data.responsible.id', $this->w->employee->employee_id);

    // A room holding custody keeps its department.
    $record = w3Custody($this->hrd);
    DB::table('custody_records')->where('id', $record->id)->update(['room_id' => $this->room]);
    $this->patchJson("/api/v1/rooms/{$this->room}", ['department_id' => $this->w->it->id, 'general' => false, 'responsible_employee_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('department_id');
    expect(DB::table('audit_logs')->where('subject_id', $this->room)->where('actor_user_id', $this->w->hr->id)->count())->toBeGreaterThanOrEqual(2);
});

it('resolves the effective responsible (own, else follower, else head) and lets the follower open the room', function () {
    $room = Room::query()->findOrFail($this->room);
    expect($room->responsibleEmployeeId())->toBe($this->w->manager->employee_id);

    rtAs($this->w->colleague);
    $this->getJson("/api/v1/rooms/{$this->room}")->assertNotFound();
    $this->getJson('/api/v1/rooms')->assertOk()->assertJsonCount(0, 'data');

    DepartmentCustodyFollower::query()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id, 'appointed_at' => now()]);
    expect($room->responsibleEmployeeId())->toBe($this->w->colleague->employee_id);
    $this->getJson("/api/v1/rooms/{$this->room}")->assertOk()->assertJsonPath('data.abilities', ['update' => false, 'set_responsible' => false]);
    $this->getJson('/api/v1/rooms')->assertOk()->assertJsonCount(1, 'data');

    // Once the head names another responsible, the follower no longer sees the room.
    rtAs($this->w->manager);
    $this->getJson("/api/v1/rooms/{$this->room}")->assertOk()->assertJsonPath('data.abilities', ['update' => false, 'set_responsible' => true]);
    $this->patchJson("/api/v1/rooms/{$this->room}", ['responsible_employee_id' => $this->w->employee->employee_id])->assertOk();
    expect($room->refresh()->responsibleEmployeeId())->toBe($this->w->employee->employee_id);
    rtAs($this->w->colleague);
    $this->getJson("/api/v1/rooms/{$this->room}")->assertNotFound();
});

it('lists with filters inside the scope only', function () {
    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->ops->id, 'name_ar' => 'مخزن العمليات', 'is_active' => false])->assertCreated();

    $this->getJson('/api/v1/rooms?search=dev')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->room);
    $this->getJson('/api/v1/rooms?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name_ar', 'مخزن العمليات');
    $this->getJson("/api/v1/rooms?department_id={$this->w->it->id}")->assertOk()->assertJsonCount(1, 'data');

    rtAs($this->w->manager);
    $this->getJson("/api/v1/rooms?department_id={$this->w->ops->id}")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'x'])->assertForbidden();
});

it('shows the room lines and, apart and read-only, the personal custody of its employees', function () {
    $line = w3Custody($this->w->it, '4');
    DB::table('custody_records')->where('id', $line->id)->update(['room_id' => $this->room, 'condition' => 'used', 'serial' => 'SN-1', 'notes' => 'by the window']);
    $elsewhere = w3Custody($this->w->it, '1'); // department custody with no room yet
    $laptop = w3Custody($this->w->employee->employee, '1');
    DB::table('employees')->where('id', $this->w->employee->employee_id)->update(['room_id' => $this->room]);

    rtAs($this->w->storekeeper);
    $data = $this->getJson("/api/v1/rooms/{$this->room}/custody")->assertOk()->json('data');

    expect(collect($data['lines'])->pluck('id')->all())->toBe([$line->id])
        ->and($data['lines'][0])->toMatchArray(['room_id' => $this->room, 'condition' => 'used', 'serial' => 'SN-1', 'notes' => 'by the window', 'open_quantity' => '4.000'])
        ->and(collect($data['personal'])->pluck('id')->all())->toBe([$laptop->id])
        ->and($data['personal'][0]['employee']['id'])->toBe($this->w->employee->employee_id)
        ->and($data['room']['id'])->toBe($this->room)
        ->and(collect($data['lines'])->pluck('id'))->not->toContain($elsewhere->id);

    rtAs($this->w->employee);
    $this->getJson("/api/v1/rooms/{$this->room}/custody")->assertNotFound();
});
