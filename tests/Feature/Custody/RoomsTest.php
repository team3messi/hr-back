<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Models\Room;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CustodyFixtures.php';

/*
| Rooms (RM-R1, RM-R3, RM-R8, RM-R11, V45): CRUD, the department head in charge, the room's contents view. The security specs (tests/Security/Rooms) cover the access matrix; these cover the rest.
*/

function rtAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

beforeEach(function () {
    $this->w = custodyWorld();
    $this->hrd = Department::factory()->create();
    $this->hrd->forceFill(['is_admin_hr' => true])->save();
    rtAs($this->w->hr);
    $this->room = (string) $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'غرفة البرمجة 1', 'name_en' => 'Dev 1', 'code' => 'IT-R1'])
        ->assertCreated()
        ->assertJsonPath('data.general', false)
        ->assertJsonPath('data.abilities', ['update' => true])
        ->json('data.id');
});

it('validates rooms on their final state: department, code, general rules', function () {
    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'x', 'code' => 'IT-R1'])->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->postJson('/api/v1/rooms', ['department_id' => (string) str()->uuid7(), 'name_ar' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('department_id');

    // HR turns the room into a general one: refused outside the HR department.
    $this->patchJson("/api/v1/rooms/{$this->room}", ['general' => true])->assertUnprocessable()->assertJsonValidationErrors('general');
    $this->patchJson('/api/v1/rooms/'.strtoupper($this->room), ['department_id' => strtoupper($this->hrd->id), 'general' => true, 'name_en' => 'Kitchen'])
        ->assertOk()->assertJsonPath('data.general', true)->assertJsonPath('data.department_id', $this->hrd->id)
        ->assertJsonMissingPath('data.responsible');

    // A room holding custody keeps its department.
    $record = makeCustody($this->hrd);
    DB::table('custody_records')->where('id', $record->id)->update(['room_id' => $this->room]);
    $this->patchJson("/api/v1/rooms/{$this->room}", ['department_id' => $this->w->it->id, 'general' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('department_id');
    expect(DB::table('audit_logs')->where('subject_id', $this->room)->where('actor_user_id', $this->w->hr->id)->count())->toBeGreaterThanOrEqual(2);
});

it('is in the charge of the department head only (V45: no room responsible, no follower)', function () {
    $room = Room::query()->findOrFail($this->room);
    expect($room->headEmployeeId())->toBe($this->w->manager->employee_id);

    rtAs($this->w->colleague);
    $this->getJson("/api/v1/rooms/{$this->room}")->assertNotFound();
    $this->getJson('/api/v1/rooms')->assertOk()->assertJsonCount(0, 'data');

    rtAs($this->w->manager);
    $this->getJson("/api/v1/rooms/{$this->room}")->assertOk()->assertJsonPath('data.abilities', ['update' => false]);
    $this->getJson('/api/v1/rooms')->assertOk()->assertJsonCount(1, 'data');
    // Only HR edits a room: the head may not even name a responsible any more.
    $this->patchJson("/api/v1/rooms/{$this->room}", ['name_ar' => 'x'])->assertForbidden();
    $this->patchJson("/api/v1/rooms/{$this->room}", ['responsible_employee_id' => $this->w->employee->employee_id])->assertForbidden();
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
    $line = makeCustody($this->w->it, '4');
    DB::table('custody_records')->where('id', $line->id)->update(['room_id' => $this->room, 'condition' => 'used', 'serial' => 'SN-1', 'notes' => 'by the window']);
    $elsewhere = makeCustody($this->w->it, '1'); // department custody with no room yet
    $laptop = makeCustody($this->w->employee->employee, '1');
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

it('takes optional members when a room is created or edited: they get the room, the list is replaced (R8)', function () {
    // The room of the beforeEach has no members yet.
    $this->getJson("/api/v1/rooms/{$this->room}")->assertOk()->assertJsonPath('data.members', []);

    $created = $this->postJson('/api/v1/rooms', [
        'department_id' => $this->w->it->id, 'name_ar' => 'غرفة الفريق',
        'member_ids' => [$this->w->employee->employee_id, strtoupper($this->w->colleague->employee_id)],
    ])->assertCreated()->assertJsonCount(2, 'data.members');
    $id = (string) $created->json('data.id');

    expect(DB::table('employees')->where('room_id', $id)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->w->employee->employee_id, $this->w->colleague->employee_id])->sort()->values()->all());
    expect(DB::table('audit_logs')->where('subject_id', $this->w->employee->employee_id)->where('actor_user_id', $this->w->hr->id)->exists())->toBeTrue();

    // Replacing: the colleague leaves, the manager joins (and leaves no other room behind).
    $this->patchJson("/api/v1/rooms/{$id}", ['member_ids' => [$this->w->employee->employee_id, $this->w->manager->employee_id]])
        ->assertOk()->assertJsonCount(2, 'data.members');
    expect(DB::table('employees')->where('id', $this->w->colleague->employee_id)->value('room_id'))->toBeNull()
        ->and(DB::table('employees')->where('id', $this->w->manager->employee_id)->value('room_id'))->toBe($id);

    // An employee has one room: adding them to another room moves them.
    $this->patchJson("/api/v1/rooms/{$this->room}", ['member_ids' => [$this->w->employee->employee_id]])->assertOk();
    expect(DB::table('employees')->where('id', $this->w->employee->employee_id)->value('room_id'))->toBe($this->room);

    // Without member_ids nothing changes; an empty list clears the room.
    $this->patchJson("/api/v1/rooms/{$this->room}", ['name_en' => 'Dev 1 renamed'])->assertOk()->assertJsonCount(1, 'data.members');
    $this->patchJson("/api/v1/rooms/{$this->room}", ['member_ids' => []])->assertOk()->assertJsonCount(0, 'data.members');

    // The list shows how many (the employee moved away, so the manager is left); its rows carry no member names.
    $row = collect($this->getJson('/api/v1/rooms?per_page=50')->assertOk()->json('data'))->firstWhere('id', $id);
    expect($row['members_count'])->toBe(1)->and($row)->not->toHaveKey('members');
});

it('refuses a member who is not an active employee, and the head cannot set members (HR only)', function () {
    $terminated = $this->w->colleague;
    $terminated->employee->forceFill(['status' => 'terminated', 'terminated_at' => '2026-11-01'])->save();

    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'x', 'member_ids' => [$terminated->employee_id]])
        ->assertUnprocessable()->assertJsonValidationErrors('member_ids.0');
    $this->postJson('/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'x', 'member_ids' => [(string) str()->uuid7()]])
        ->assertUnprocessable()->assertJsonValidationErrors('member_ids.0');
    expect(DB::table('rooms')->where('name_ar', 'x')->count())->toBe(0);

    rtAs($this->w->manager);
    $this->patchJson("/api/v1/rooms/{$this->room}", ['member_ids' => [$this->w->employee->employee_id]])->assertForbidden();
    expect(DB::table('employees')->where('room_id', $this->room)->count())->toBe(0);
});
