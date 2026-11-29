<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (docs/the rooms decisions RM-R1, RM-R2, RM-R11, FULL tier, security review, 2026-11-23). Target: tests/Security/Rooms/.
 * Picks: RoomsSupport.php.
 * - RM-R1 / picks: rooms are created and edited by HR; a general room is an HR-department room;
 * - V45 (replaces RM-R2): a room has no responsible of its own; its department's head is in charge; nobody but HR edits
 * a room, and the head cannot set anything on it;
 * - RM-R11: rooms, room custody and room counts are seen by HR, the head of the room's EXACT department (decided: not a
 * parent department's head) and the storekeeper; EVERYONE ELSE gets 404 (the same as an unknown id), and employees see
 * no room list at all.
 * Tagged: fails today (no rooms).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/RoomsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = rmWorld();
});

it('ROOMS (RM-R1): only HR creates rooms; a general room belongs to the HR department', function () {
    foreach (['manager', 'storekeeper', 'employee', 'ceo', 'deputy', 'sysadmin'] as $who) {
        $s = rmCall($this->w->{$who}, 'POST', '/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'غرفة X'])->status();
        expect($s)->toBe(403, "ROOMS: {$who} created a room ({$s})");
    }
    expect(DB::table('rooms')->count())->toBe(0);
    rmRoom($this->w->hr, $this->w->it);
    expect(rmCall($this->w->hr, 'POST', '/api/v1/rooms', ['department_id' => $this->w->it->id, 'name_ar' => 'مطبخ', 'general' => true])->status())
        ->toBe(422, 'R1: a general room outside the HR department was created');
    rmRoom($this->w->hr, $this->w->hrd, ['name_ar' => 'قاعة الاجتماعات', 'general' => true]);
});

it('ROOMS (V45): nobody but HR edits a room; the department head cannot name a responsible or change anything', function () {
    $itRoom = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 1']);
    $opsRoom = rmRoom($this->w->hr, $this->w->ops);
    $general = rmRoom($this->w->hr, $this->w->hrd, ['general' => true]);

    foreach (['name_ar' => 'اسم آخر', 'responsible_employee_id' => $this->w->colleague->employee_id, 'general' => true] as $field => $value) {
        expect(rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$itRoom}", [$field => $value])->status())->toBe(403, "V45: the head changed {$field}");
    }
    $room = DB::table('rooms')->where('id', $itRoom)->first();
    expect([$room->name_ar, (bool) $room->general, $room->department_id])->toBe(['غرفة البرمجة 1', false, $this->w->it->id])
        ->and(Schema::hasColumn('rooms', 'responsible_employee_id'))->toBeFalse();
    foreach (['another department\'s room' => $opsRoom, 'a general room' => $general] as $what => $id) {
        expect(rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$id}", ['name_ar' => 'x'])->status())->toBe(404, "V45: the IT head edited {$what}");
    }
    expect(rmCall($this->w->hr, 'PATCH', "/api/v1/rooms/{$general}", ['name_en' => 'Hall'])->status())->toBe(200);
});

it('ROOMS (RM-R11): HR, the room department\'s head and the storekeeper see the room; everyone else 404, like an unknown id', function () {
    $room = rmRoom($this->w->hr, $this->w->it);
    $unknown = (string) str()->uuid7();
    $fail = [];
    foreach (['hr' => 200, 'manager' => 200, 'storekeeper' => 200, 'colleague' => 404, 'employee' => 404, 'topManager' => 404, 'opsHead' => 404, 'opsWorker' => 404, 'ceo' => 404, 'deputy' => 404, 'sysadmin' => 404] as $who => $want) {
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
    $itRoom = rmRoom($this->w->hr, $this->w->it);
    $opsRoom = rmRoom($this->w->hr, $this->w->ops);
    $ids = function (string $who): ?array {
        $r = rmCall($this->w->{$who}, 'GET', '/api/v1/rooms?per_page=100');

        return $r->status() === 200 ? collect((array) $r->json('data'))->pluck('id')->sort()->values()->all() : ($r->status() === 403 ? [] : null);
    };
    $both = collect([$itRoom, $opsRoom])->sort()->values()->all();
    expect($ids('hr'))->toBe($both)
        ->and($ids('storekeeper'))->toBe($both)
        ->and($ids('manager'))->toBe([$itRoom], 'R11: the IT head lists rooms of another department')
        ->and($ids('colleague'))->toBe([], 'R11: a department colleague lists rooms (V45: no room responsible)')
        ->and($ids('topManager'))->toBe([], 'R11 (decided): the parent department\'s head lists the IT rooms (exact department only, not the subtree)')
        ->and($ids('employee'))->toBe([], 'R11: an employee sees rooms')
        ->and($ids('opsWorker'))->toBe([])
        ->and($ids('sysadmin'))->toBe([]);
});
