<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (docs/the rooms decisions RM-R10, §5 + the decided decisions of 2026-11-23, FULL tier, security review). Target: tests/Security/Rooms/.
 * Written from the plan and the decided pins only (not from the implementation).
 * DECIDED: (1) POST store/imports with template=rooms; a sheet without the form's labels → error. (2) labels are cells,
 * the value in the next cell or after the colon; the table is found by its column titles. (3) the room text matches an
 * existing ACTIVE room exactly (name_ar / name_en / code); a department-only match or an unknown text → needs_choice;
 * rooms are NEVER created by an import. (4) اسم مسؤول الغرفة is informational: a mismatch = warning; it never sets the
 * responsible. (5) condition جديد / مستعمل / تالف (or new / used / damaged); empty = error; "1مستعمل+1جديد" is split.
 * (6) choices: `sheet` = the 1-based sheet index as a string. (7) template=rooms is HR ONLY (storekeeper 403).
 * (8) export room_inventory: RM-R11 viewers within their scope, one sheet per room in the form's layout; filters
 * room_id / department_id, scope first.
 * PICK (review): a room choice is {sheet: "<n>", room_id} (no row); rows become registration handovers (RM-R4-2).
 * Tagged: fails today (no rooms template).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

require_once __DIR__.'/RoomsSupport.php';
require_once dirname(__DIR__).'/StoreImport/StoreImportSupport.php';
require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

/**
 * One sheet per room in the form's layout. $sheets: list of [room text, responsible text, lines: list<[item, qty, condition, serial?]>, labels?].
 */
function riXlsx(array $sheets): string
{
    $path = sys_get_temp_dir().'/ri-'.bin2hex(random_bytes(6)).'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ($sheets as $i => $sheet) {
        $s = $i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
        $s->setName('غرفة '.($i + 1));
        $labels = $sheet[3] ?? true;
        $writer->addRow(Row::fromValues(['استمارة جرد محتويات الغرفة']));
        $writer->addRow(Row::fromValues($labels ? ['اسم الغرفة / او القسم :', $sheet[0]] : ['', $sheet[0]]));
        $writer->addRow(Row::fromValues($labels ? ['تاريخ الجرد:', '2026-11-20'] : ['', '2026-11-20']));
        $writer->addRow(Row::fromValues(['ت', 'اسم المادة أو الغرض', 'العدد', 'الحالة', 'الرقم التسلسلي', 'ملاحظات']));
        foreach ($sheet[2] as $n => $line) {
            $writer->addRow(Row::fromValues([$n + 1, $line[0], $line[1], $line[2], $line[3] ?? '', '']));
        }
        $writer->addRow(Row::fromValues($labels ? ['اسم مسؤول الغرفة :', $sheet[1]] : ['', $sheet[1]]));
    }
    $writer->close();

    return $path;
}

function riUpload(User $u, string $path): TestResponse
{
    rmAs($u);

    return test()->withHeaders(['Accept' => 'application/json'])->post('/api/v1/store/imports', [
        'file' => new UploadedFile($path, 'rooms.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        'template' => 'rooms',
    ]);
}

function riImport(User $u, string $path): string
{
    $r = riUpload($u, $path);
    expect($r->status())->toBe(202, 'R10: the rooms import answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));

    return (string) $r->json('data.id');
}

/** @return list<string> the statuses of a sheet's rows (sheet = 1-based index as a string) */
function riStatuses(User $u, string $id, string $sheet): array
{
    return collect(siRows($u, $id, $sheet))->pluck('status')->values()->all();
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 1', 'code' => 'SW-1', 'responsible_employee_id' => $this->w->colleague->employee_id]);
    $this->opsRoom = rmRoom($this->w->hr, $this->w->ops, ['name_ar' => 'مخزن العمليات']);
    $this->ac = StoreItem::factory()->returnable()->create(['name_ar' => 'مكيف هواء']);
    $this->resp = (string) $this->w->colleague->employee->full_name_ar;
});

it('ROOMS-IMPORT (7): the rooms template is HR only; the storekeeper and everyone else get 403', function () {
    $file = riXlsx([['غرفة البرمجة 1', $this->resp, [['مكيف هواء', 1, 'مستعمل']]]]);
    expect(riUpload($this->w->hr, $file)->status())->toBe(202);
    foreach (['storekeeper', 'manager', 'colleague', 'employee', 'ceo', 'sysadmin'] as $who) {
        expect(riUpload($this->w->{$who}, $file)->status())->toBe(403, "R10: {$who} imported room contents");
    }
});

it('ROOMS-IMPORT (3, 6): an exact active room matches; a department-only or unknown room needs a choice; rooms are never created', function () {
    DB::table('rooms')->insert(['id' => (string) str()->uuid7(), 'department_id' => $this->w->it->id, 'name_ar' => 'غرفة قديمة', 'general' => false, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
    $rooms = DB::table('rooms')->count();
    $id = riImport($this->w->hr, riXlsx([
        ['غرفة البرمجة 1', $this->resp, [['مكيف هواء', 1, 'مستعمل']]],        // exact name → ok
        ['SW-1', $this->resp, [['مكيف هواء', 1, 'جديد']]],                     // exact code → ok
        [(string) $this->w->it->name_ar, '', [['مكيف هواء', 1, 'جديد']]],      // department only → needs_choice
        ['غرفة لا وجود لها', '', [['مكيف هواء', 1, 'جديد']]],                 // unknown → needs_choice
        ['غرفة قديمة', '', [['مكيف هواء', 1, 'جديد']]],                        // inactive → needs_choice
    ]));
    $hr = $this->w->hr;
    expect(riStatuses($hr, $id, '1'))->not->toContain('needs_choice')->not->toContain('error')
        ->and(riStatuses($hr, $id, '2'))->not->toContain('needs_choice');
    foreach (['3', '4', '5'] as $sheet) {
        expect(in_array('needs_choice', riStatuses($hr, $id, $sheet), true))->toBeTrue("R10: sheet {$sheet} matched a room without a choice");
    }
    siConfirm($hr, $id);
    expect(DB::table('rooms')->count())->toBe($rooms, 'R10: an import created a room');
    siChoices($hr, $id, [['sheet' => '3', 'room_id' => $this->room], ['sheet' => '4', 'room_id' => $this->room], ['sheet' => '5', 'room_id' => $this->room]])->assertOk();
    expect(siConfirm($hr, $id)->status())->toBe(200)->and(DB::table('rooms')->count())->toBe($rooms);
});

it('ROOMS-IMPORT (4, 5, 1): a responsible mismatch only warns; conditions are required and a mixed one is split; a sheet without labels is an error', function () {
    $id = riImport($this->w->hr, riXlsx([
        ['غرفة البرمجة 1', 'شخص آخر تماماً', [['مكيف هواء', 2, '1مستعمل+1جديد'], ['مكيف هواء', 1, 'damaged'], ['مكيف هواء', 1, '']]],
        ['غرفة البرمجة 1', $this->resp, [['مكيف هواء', 1, 'جديد']], false],
    ]));
    $hr = $this->w->hr;
    $rows = collect(siRows($hr, $id, '1'));
    expect(in_array('warning', $rows->pluck('status')->all(), true))->toBeTrue('R10 (4): a responsible mismatch is not a warning')
        ->and(in_array('error', $rows->pluck('status')->all(), true))->toBeTrue('R10 (5): an empty condition is not an error');
    expect(in_array('error', riStatuses($hr, $id, '2'), true))->toBeTrue('R10 (1): a sheet without the form\'s labels is not an error');
    expect(siConfirm($hr, $id)->status())->toBe(422, 'R10: the import with error rows was applied');
    expect(DB::table('rooms')->where('id', $this->room)->value('responsible_employee_id'))->toBe($this->w->colleague->employee_id, 'R10 (4): the import set the responsible');

    $ok = riImport($hr, riXlsx([['غرفة البرمجة 1', $this->resp, [['مكيف هواء', 2, '1مستعمل+1جديد'], ['مكيف هواء', 1, 'damaged']]]]));
    $movements = DB::table('stock_movements')->count();
    expect(siConfirm($hr, $ok)->status())->toBe(200);
    expect(collect(rmRoomRecords($this->room))->map(fn ($r): string => $r->condition.':'.(float) $r->quantity)->sort()->values()->all())
        ->toBe(['damaged:1', 'new:1', 'used:1'], 'R10 (5): the mixed condition was not split, or a condition was lost')
        ->and(DB::table('stock_movements')->count())->toBe($movements, 'R10: an imported room row moved stock (registration handovers have none)')
        ->and(DB::table('handovers')->where('kind', 'registration')->where('room_id', $this->room)->exists())->toBeTrue('R10: the rows are not registration handovers');
});

it('ROOMS-EXPORT (8): room_inventory for the RM-R11 viewers within their scope, one sheet per room in the form\'s layout', function () {
    rmRegister($this->w->hr, $this->room, [['item_id' => $this->ac->id, 'quantity' => 1, 'condition' => 'used']])->assertCreated();
    foreach (['employee', 'opsWorker', 'ceo', 'sysadmin'] as $who) {
        expect(expPost($this->w->{$who}, 'room_inventory', [])->status())->toBe(403, "R10: {$who} exported room contents");
    }
    foreach (['room_id' => $this->opsRoom, 'department_id' => $this->w->ops->id] as $key => $value) {
        $s = expPost($this->w->manager, 'room_inventory', [$key => $value])->status();
        expect($s)->toBeIn([403, 422], "R10: the IT head exported OPS rooms through {$key} ({$s})");
        $this->travel(11)->minutes();
    }
    $path = expDownload($this->w->manager, expRun($this->w->manager, 'room_inventory', []));
    $reader = new Reader;
    $reader->open($path);
    $sheets = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        $cells = [];
        foreach ($sheet->getRowIterator() as $row) {
            array_push($cells, ...array_map('strval', $row->toArray()));
        }
        $sheets[] = implode(' | ', $cells);
    }
    $reader->close();
    expect($sheets)->toHaveCount(1, 'R10: the IT head\'s export does not hold exactly its one room')
        ->and($sheets[0])->toContain('استمارة جرد محتويات الغرفة')->toContain('غرفة البرمجة 1')->toContain('مكيف هواء')->toContain('اسم مسؤول الغرفة')
        ->and(str_contains($sheets[0], 'مخزن العمليات'))->toBeFalse();
});
