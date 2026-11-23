<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (rooms FULL review: S1 the developer, S2 the developer, S3 the developer, S4 the developer; security review, 2026-11-23).
 * Untagged probes that pass are guards; a failing one is a finding and stays tagged.
 * (1) RM-R11 through other doors: a plain IT employee reads no room name / id via department or record custody endpoints;
 * (2) a FORMER responsible (replaced) loses the room, the signing and the file links at once (a link minted before
 * the change no longer opens);
 * (3) a transfer never leaves custody in a room of another department than its holder department;
 * (4) the head cannot make an inactive or terminated employee responsible;
 * (5) a filter never widens the room list (scope first);
 * (6) an item name with XML / HTML markup is escaped in the .docx (valid XML, the text kept literally, no injection).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/RoomsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'RMSECRETROOM غرفة', 'responsible_employee_id' => $this->w->colleague->employee_id]);
    $this->opsRoom = rmRoom($this->w->hr, $this->w->ops);
    $this->ac = StoreItem::factory()->returnable()->create(['name_ar' => 'مكيف هواء']);
    rmRegister($this->w->hr, $this->room, [['item_id' => $this->ac->id, 'quantity' => 1, 'condition' => 'used']])->assertCreated();
    $this->record = rmRoomRecords($this->room)[0];
});

it('PROBE (1): a plain IT employee reads no room name or id through the department or record custody endpoints', function () {
    $leak = [];
    foreach (["/api/v1/departments/{$this->w->it->id}/custody", "/api/v1/custody/{$this->record->id}", '/api/v1/custody?per_page=100'] as $uri) {
        $r = rmCall($this->w->employee, 'GET', $uri);
        if ($r->status() === 200 && (str_contains((string) $r->getContent(), $this->room) || str_contains((string) $r->getContent(), 'RMSECRETROOM'))) {
            $leak[] = "{$uri} shows the room";
        }
    }
    expect($leak)->toBe([], "R11 leak:\n".implode("\n", $leak));
});

it('PROBE (2): a replaced responsible loses the room, the signing and the links at once', function () {
    InventoryCountScheduleProbe::open($this->w, $this->room);
    $count = (string) DB::table('inventory_counts')->where('room_id', $this->room)->value('id');
    $url = (string) rmCall($this->w->colleague, 'GET', "/api/v1/inventory-counts/{$count}/pdf-link")->assertOk()->json('data.url');
    rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$this->room}", ['responsible_employee_id' => $this->w->employee->employee_id])->assertOk();
    expect(rmCall($this->w->colleague, 'GET', "/api/v1/rooms/{$this->room}")->status())->toBe(404)
        ->and(rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->status())->toBeIn([403, 404], 'PROBE (2): the former responsible signed')
        ->and(rmCall($this->w->colleague, 'GET', "/api/v1/inventory-counts/{$count}/pdf-link")->status())->toBe(404);
    app('auth')->forgetGuards();
    expect(test()->get($url)->status())->toBeIn([403, 404], 'PROBE (2): a link minted by the former responsible still opens');
});

it('PROBE (3): a transfer never leaves custody in a room of another department than its holder', function () {
    $r = rmCall($this->w->storekeeper, 'POST', "/api/v1/custody/{$this->record->id}/transfer", ['room_id' => $this->opsRoom]);
    $row = DB::table('custody_records')->where('item_id', $this->ac->id)->where('status', 'open')->first();
    $roomDept = $row?->room_id === null ? null : DB::table('rooms')->where('id', $row->room_id)->value('department_id');
    expect($row?->room_id === null || $roomDept === $row->holder_department_id)
        ->toBeTrue("PROBE (3): after {$r->status()} the custody sits in a room of another department than its holder");
});

it('PROBE (4, 5): no inactive responsible; a filter never widens the room list', function () {
    $this->w->employee->employee->forceFill(['status' => 'terminated', 'terminated_at' => '2026-11-01'])->save();
    expect(rmCall($this->w->manager, 'PATCH', "/api/v1/rooms/{$this->room}", ['responsible_employee_id' => $this->w->employee->employee_id])->status())->toBe(422, 'PROBE (4): a terminated employee was made responsible');
    $this->w->employee->forceFill(['is_active' => false])->save();
    foreach ([['department_id' => $this->w->ops->id], ['q' => 'غرفة'], ['general' => 1]] as $q) {
        $ids = collect((array) rmCall($this->w->manager, 'GET', '/api/v1/rooms?'.http_build_query([...$q, 'per_page' => 100]))->json('data'))->pluck('id')->all();
        expect(in_array($this->opsRoom, $ids, true))->toBeFalse('PROBE (5): the IT head lists the OPS room with '.json_encode($q));
    }
});

it('PROBE (6): an item name with XML / HTML markup is escaped in the .docx (valid XML, literal text, no injected run)', function () {
    $evil = 'RMX</w:t></w:r><w:r><w:t>INJECTED<b>bold</b>&"\'';
    rmRegister($this->w->hr, $this->room, [['item_name' => $evil, 'quantity' => 1, 'condition' => 'new']])->assertCreated();
    InventoryCountScheduleProbe::open($this->w, $this->room);
    $count = (string) DB::table('inventory_counts')->where('room_id', $this->room)->value('id');
    $url = (string) rmCall($this->w->hr, 'GET', "/api/v1/inventory-counts/{$count}/docx-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $path = tempnam(sys_get_temp_dir(), 'rb').'.docx';
    file_put_contents($path, test()->get($url)->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    $dom = new DOMDocument;
    expect(@$dom->loadXML($xml))->toBeTrue('PROBE (6): the .docx XML is broken by the item name');
    $texts = collect(iterator_to_array($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 't')))->map(fn ($n): string => $n->textContent);
    expect($texts->contains(fn (string $t): bool => str_contains($t, 'RMX</w:t>')))->toBeTrue('PROBE (6): the markup is not kept as literal text')
        ->and($texts->contains(fn (string $t): bool => $t === 'INJECTED<b>bold</b>&"\''))->toBeFalse('PROBE (6): the name injected a separate text run');
});

final class InventoryCountScheduleProbe
{
    public static function open(stdClass $w, string $room): void
    {
        rmCall($w->hr, 'POST', '/api/v1/inventory-schedules', ['room_id' => $room, 'frequency' => 'monthly', 'next_due_on' => now()->toDateString()])->assertCreated();
        app(ProcessInventoryCounts::class)->handle();
    }
}

it('PROBE (7): the signing password check is throttled (no password-guessing oracle); the right password is refused while throttled', function () {
    InventoryCountScheduleProbe::open($this->w, $this->room);
    $count = (string) DB::table('inventory_counts')->where('room_id', $this->room)->value('id');
    $statuses = [];
    for ($i = 0; $i < 12; $i++) {
        $statuses[] = rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => "wrong-{$i}"])->status();
    }
    expect(in_array(429, $statuses, true))->toBeTrue('PROBE (7): 12 wrong passwords in a minute were never throttled')
        ->and(rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->status())->toBe(429, 'PROBE (7): the right password works while throttled (the oracle stays open)')
        ->and(DB::table('inventory_counts')->where('id', $count)->value('signed_at'))->toBeNull();
});
