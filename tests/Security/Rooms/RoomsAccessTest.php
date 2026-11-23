<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (docs/the rooms decisions RM-R1, RM-R2, RM-R11, FULL tier, security review, 2026-11-23). Target: tests/Security/Rooms/.
 * Written from the approved plan only (not from the implementation). Picks: RoomsSupport.php.
 * - RM-R1 / picks: rooms are created and edited by HR; a general room is an HR-department room and needs a responsible;
 * - RM-R2: a department head sets the responsible of ITS OWN department's rooms only, to an employee of that department
 * only, and changes nothing else; HR sets the responsible of general rooms (any active employee); audited;
 * - RM-R11: rooms, room custody and room counts are seen by HR, the head of the room's EXACT department (decided: not a
 * parent department's head), the room's responsible
 * and the storekeeper; EVERYONE ELSE gets 404 (the same as an unknown id), and employees see no room list at all.
 * Tagged: fails today (no rooms).
 */

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/RoomsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = rmWorld();
});

it('ROOMS (RM-R1): only HR creates rooms; a general room belongs to the HR department and needs a responsible', function () {
    foreach (['manager', 'storekeeper', 'employee', 'ceo', 'deputy', 'sysadmin'] as $who) {
        $s = rmCall($this->w->{$who}, 'POST', '/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'غرفة X'])->status();
        expect($s)->toBe(403, "ROOMS: {$who} created a room ({$s})");
    }
    expect(DB::table('rooms')->count())->toBe(0);
    rmRoom($this->w->hr, $this->w->it);
    expect(rmCall($this->w->hr, 'POST', '/api/v1/rooms', ['department_id' => $this->w->hrd->id, 'name_ar' => 'قاعة الاجتماعات', 'general' => true])->status())
        ->toBe(422, 'R1: a general room without a responsible was created');
    expect(rmCall($this->w->hr, 'POST', '/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'مطبخ', 'general' => true, 'responsible_employee_id' => $this->w->opsWorker->employee_id])->status())
        ->toBe(422, 'R1: a general room outside the HR department was created');
    rmRoom($this->w->hr, $this->w->hrd, ['name_ar' => 'قاعة الاجتماعات', 'general' => true, 'responsible_employee_id' => $this->w->opsWorker->employee_id]);
});

it('ROOMS (RM-R2): the head sets the responsible of its own department\'s rooms, to its own employees only, and nothing else', function () {
    $itRoom = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 1']);
    $opsRoom = rmRoom($this->w->hr, $this->w->ops);
    $general = rmRoom($this->w->hr, $this->w->hrd, ['general' => true, 'responsible_employee_id' => $this->w->opsWorker->employee_id]);

    expect(rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$itRoom}", ['responsible_employee_id' => $this->w->colleague->employee_id])->status())->toBe(200);
    expect(DB::table('rooms')->where('id', $itRoom)->value('responsible_employee_id'))->toBe($this->w->colleague->employee_id);
    expect(rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$itRoom}", ['responsible_employee_id' => $this->w->opsWorker->employee_id])->status())
        ->toBe(422, 'R2: the head made an employee of another department responsible');
    rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$itRoom}", ['name_ar' => 'اسم آخر', 'general' => true, 'department_id' => $this->w->ops->id]);
    $room = DB::table('rooms')->where('id', $itRoom)->first();
    expect([$room->name_ar, (bool) $room->general, $room->department_id])->toBe(['غرفة البرمجة 1', false, $this->w->it->id], 'R2: the head changed more than the responsible');
    foreach (['another department\'s room' => $opsRoom, 'a general room' => $general] as $what => $id) {
        expect(rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$id}", ['responsible_employee_id' => $this->w->colleague->employee_id])->status())
            ->toBe(404, "R2: the IT head edited {$what}");
    }
    expect(rmCall($this->w->hr, 'PATCH', "/api/v1/rooms/{$general}", ['responsible_employee_id' => $this->w->employee->employee_id])->status())->toBe(200, 'R2: HR cannot set a general room\'s responsible');
    expect(DB::table('audit_logs')->where('subject_id', $itRoom)->where('actor_user_id', $this->w->manager->id)->exists())->toBeTrue('R2: the responsible change is not audited');
});

it('ROOMS (RM-R11): HR, the room department\'s head, the responsible and the storekeeper see the room; everyone else 404, like an unknown id', function () {
    $room = rmRoom($this->w->hr, $this->w->it, ['responsible_employee_id' => $this->w->colleague->employee_id]);
    $unknown = (string) str()->uuid7();
    $fail = [];
    foreach (['hr' => 200, 'manager' => 200, 'colleague' => 200, 'storekeeper' => 200, 'employee' => 404, 'topManager' => 404, 'opsHead' => 404, 'opsWorker' => 404, 'ceo' => 404, 'deputy' => 404, 'sysadmin' => 404] as $who => $want) {
        foreach (["/api/v1/rooms/{$room}", "/api/v1/rooms/{$room}/custody"] as $uri) {
            $s = rmCall($this->w->{$who}, 'GET', $uri)->status();
            if ($s !== $want) {
                $fail[] = "{$who} GET {$uri}: {$s} (expected {$want})";
            }
            if ($want === 404 && rmCall($this->w->{$who}, 'GET', str_replace($room, $unknown, $uri))->status() !== 404) {
                $fail[] = "{$who}: an unknown room does not answer 404 the same way";
            }
        }
    }
    expect($fail)->toBe([], "R11:\n".implode("\n", $fail));
});

it('ROOMS (RM-R11): the room list shows each viewer exactly the rooms it may open; an employee sees no room at all', function () {
    $itRoom = rmRoom($this->w->hr, $this->w->it, ['responsible_employee_id' => $this->w->colleague->employee_id]);
    $opsRoom = rmRoom($this->w->hr, $this->w->ops);
    $ids = function (string $who): ?array {
        $r = rmCall($this->w->{$who}, 'GET', '/api/v1/rooms?per_page=100');

        return $r->status() === 200 ? collect((array) $r->json('data'))->pluck('id')->sort()->values()->all() : ($r->status() === 403 ? [] : null);
    };
    $both = collect([$itRoom, $opsRoom])->sort()->values()->all();
    expect($ids('hr'))->toBe($both)
        ->and($ids('storekeeper'))->toBe($both)
        ->and($ids('manager'))->toBe([$itRoom], 'R11: the IT head lists rooms of another department')
        ->and($ids('colleague'))->toBe([$itRoom], 'R11: the responsible lists rooms it is not responsible for')
        ->and($ids('topManager'))->toBe([], 'R11 (decided): the parent department\'s head lists the IT rooms (exact department only, not the subtree)')
        ->and($ids('employee'))->toBe([], 'R11: an employee sees rooms')
        ->and($ids('opsWorker'))->toBe([])
        ->and($ids('sysadmin'))->toBe([]);
});
