<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (docs/the rooms decisions RM-R6, RM-R7, §5, FULL tier, security review, 2026-11-23). Target: tests/Security/Rooms/.
 * Picks: RoomsSupport.php (confirmed).
 * - RM-R7: HR schedules counts per room, or per department (one count per room of that department);
 * - RM-R6: the room's responsible confirms quantity and condition and SIGNS electronically: the submit re-enters the
 * password (a wrong one → 422, nothing signed); nobody else signs; signed_at / signed_by recorded;
 * - differences go to HR (notified); the reviewer is never the counter (even one holding hr); the review applies the
 * differences, splitting by condition when needed;
 * - §5 outputs: PDF and .docx through 5-minute signed links, for the room's viewers only (RM-R11); the .docx is the
 * company's form filled in: its labels, one row per condition (never "1مستعمل+1جديد" in one row), the serial as
 * "(S/N …)", and the signature = the responsible's name and the signing time (empty while unsigned); no-store.
 * Tagged: fails today (no rooms).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/RoomsSupport.php';

/** Opens the room's count through an HR schedule due today; returns the count id. */
function rcOpen(stdClass $w, string $roomId): string
{
    $r = rmCall($w->hr, 'POST', '/api/v1/inventory-schedules', ['room_id' => $roomId, 'frequency' => 'monthly', 'next_due_on' => now()->toDateString()]);
    expect($r->status())->toBe(201, 'R7: HR cannot schedule a room count: '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 200));
    app(ProcessInventoryCounts::class)->handle();
    $id = DB::table('inventory_counts')->where('room_id', $roomId)->value('id');
    expect($id)->not->toBeNull('R7: the room schedule opened no count for the room');

    return (string) $id;
}

/** The text of a .docx (word/document.xml, all <w:t> runs joined by " | "). */
function rcDocxText(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'rc').'.docx';
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue('the .docx output is not a zip');
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    preg_match_all('/<w:t[^>]*>([^<]*)<\/w:t>/u', $xml, $m);

    return implode(' | ', $m[1]);
}

function rcFile(stdClass $w, string $countId, string $kind): TestResponse
{
    $link = rmCall($w->hr, 'GET', "/api/v1/inventory-counts/{$countId}/{$kind}-link");
    expect($link->status())->toBe(200, "§5: {$kind}-link answered ".$link->status());
    $url = (string) ($link->json('data.url') ?? $link->json('url'));
    app('auth')->forgetGuards();

    return test()->get($url);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 1', 'responsible_employee_id' => $this->w->colleague->employee_id]);
    $this->ac = StoreItem::factory()->returnable()->create(['name_ar' => 'مكيف هواء']);
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي دوار']);
    rmRegister($this->w->hr, $this->room, [
        ['item_id' => $this->ac->id, 'quantity' => 1, 'condition' => 'used', 'serial' => 'AC-778'],
        ['item_id' => $this->ac->id, 'quantity' => 1, 'condition' => 'new'],
        ['item_id' => $this->chair->id, 'quantity' => 3, 'condition' => 'new'],
    ])->assertCreated();
});

it('ROOMS (RM-R7): HR schedules per room; a department schedule opens one count per room; nobody else schedules', function () {
    $room2 = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة البرمجة 2']);
    foreach (['manager', 'colleague', 'storekeeper', 'employee'] as $who) {
        expect(rmCall($this->w->{$who}, 'POST', '/api/v1/inventory-schedules', ['room_id' => $this->room, 'frequency' => 'monthly', 'next_due_on' => now()->toDateString()])->status())
            ->toBeIn([403, 404], "R7: {$who} scheduled a room count");
    }
    rmCall($this->w->hr, 'POST', '/api/v1/inventory-schedules', ['department_id' => $this->w->it->id, 'frequency' => 'monthly', 'next_due_on' => now()->toDateString()])->assertCreated();
    app(ProcessInventoryCounts::class)->handle();
    expect(DB::table('inventory_counts')->whereIn('room_id', [$this->room, $room2])->pluck('room_id')->unique()->sort()->values()->all())
        ->toBe(collect([$this->room, $room2])->sort()->values()->all(), 'R7: a department schedule did not open one count per room');
});

it('ROOMS (RM-R6, V38): the room\'s responsible or an inventory.conduct holder signs with THEIR OWN password; nobody else; a wrong password signs nothing', function (string $signer) {
    // V38 (decision 2026-11-25): "anyone with inventory.conduct can count ANY room"; whoever submits re-enters their own
    // password and is recorded as the signer. Anyone else (not the responsible, no inventory.conduct) is refused.
    $count = rcOpen($this->w, $this->room);
    $custodyBefore = collect(rmRoomRecords($this->room))->map(fn ($r): string => $r->item_id.':'.$r->condition.':'.(float) $r->quantity)->sort()->values()->all();
    foreach (['manager', 'storekeeper', 'employee'] as $who) {
        expect(rmCall($this->w->{$who}, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->status())
            ->toBeIn([403, 404], "R6: {$who} signed the room count");
    }
    $u = $this->w->{$signer};
    expect(rmCall($u, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'wrong-password'])->status())->toBe(422, "R6: a wrong password signed ({$signer})")
        ->and(DB::table('inventory_counts')->where('id', $count)->value('signed_at'))->toBeNull();
    expect(rmCall($u, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->status())->toBe(200, "R6: {$signer} cannot sign");
    $row = DB::table('inventory_counts')->where('id', $count)->first();
    expect($row->signed_at)->not->toBeNull()
        ->and($row->signed_by_employee_id)->toBe($u->fresh()->employee_id, "R6: the recorded signer is not the submitter ({$signer})");
    $custodyAfter = collect(rmRoomRecords($this->room))->map(fn ($r): string => $r->item_id.':'.$r->condition.':'.(float) $r->quantity)->sort()->values()->all();
    expect($custodyAfter)->toBe($custodyBefore, 'V38: the count changed the room\'s custody');
})->with(['the room\'s responsible' => ['colleague'], 'an inventory.conduct holder (hr)' => ['hr']]);

it('ROOMS (RM-R6, V38): differences go to HR; the count is final and never changes custody; the removed review answers 410', function () {
    $count = rcOpen($this->w, $this->room);
    $chairLine = DB::table('inventory_count_lines')->where('inventory_count_id', $count)->whereIn('custody_record_id', DB::table('custody_records')->where('item_id', $this->chair->id)->pluck('id'))->value('id');
    $lines = DB::table('inventory_count_lines')->where('inventory_count_id', $count)->get()->map(fn ($l): array => ['id' => $l->id, 'counted_quantity' => (string) (float) $l->expected_quantity, 'condition' => null])->all();
    // PICK: a room count line may split its counted quantity by condition: conditions = [{condition, quantity}] summing to it.
    $lines = array_map(fn (array $l): array => $l['id'] === $chairLine
        ? [...$l, 'counted_quantity' => '3', 'conditions' => [['condition' => 'new', 'quantity' => '2'], ['condition' => 'damaged', 'quantity' => '1']]]
        : $l, $lines);
    rmCall($this->w->colleague, 'PUT', "/api/v1/inventory-counts/{$count}/lines", ['lines' => $lines])->assertOk();
    $hrNotices = DB::table('notifications')->where('notifiable_id', $this->w->admin->id)->count();
    $custodyBefore = collect(rmRoomRecords($this->room))->map(fn ($r): string => $r->item_id.':'.$r->condition.':'.(float) $r->quantity)->sort()->values()->all();
    rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->assertOk();
    expect(DB::table('notifications')->where('notifiable_id', $this->w->admin->id)->count())->toBeGreaterThan($hrNotices, 'R6: HR is not told of the differences');

    // V38 (decision 2026-11-25): no review step; a submitted count is final and never changes custody.
    expect(DB::table('inventory_counts')->where('id', $count)->value('status'))->toBe('completed', 'V38: a submitted count is not final');
    $this->w->colleague->assignRole('hr');
    expect(rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$count}/review", ['notes' => 'ok'])->status())->toBe(410, 'V38: the removed review step still answers');
    expect(rmCall($this->w->hr, 'POST', "/api/v1/inventory-counts/{$count}/review", ['notes' => 'ok'])->status())->toBe(410, 'V38: the removed review step still answers');
    $custodyAfter = collect(rmRoomRecords($this->room))->map(fn ($r): string => $r->item_id.':'.$r->condition.':'.(float) $r->quantity)->sort()->values()->all();
    expect($custodyAfter)->toBe($custodyBefore, 'V38: the count changed the room\'s custody');
});

it('ROOMS (§5): PDF and .docx links for the room\'s viewers only; the .docx is the form, split by condition, serial printed, signed by name and time', function () {
    $count = rcOpen($this->w, $this->room);
    foreach (['employee', 'opsHead', 'topManager', 'sysadmin'] as $who) {
        foreach (['pdf', 'docx'] as $kind) {
            expect(rmCall($this->w->{$who}, 'GET', "/api/v1/inventory-counts/{$count}/{$kind}-link")->status())->toBe(404, "§5: {$who} got the {$kind} link");
        }
    }
    $unsigned = rcDocxText(rcFile($this->w, $count, 'docx')->getContent());
    $name = (string) $this->w->colleague->employee->full_name_ar;
    expect(str_contains($unsigned, $name))->toBeFalse('§5: an unsigned count prints the responsible\'s name as signature');

    rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->assertOk();
    $file = rcFile($this->w, $count, 'docx');
    expect($file->status())->toBe(200)
        ->and((string) $file->headers->get('Cache-Control'))->toContain('no-store');
    $text = rcDocxText($file->getContent());
    foreach (['استمارة جرد محتويات الغرفة', 'اسم المادة أو الغرض', 'الحالة', 'اسم مسؤول الغرفة', 'التوقيع', 'غرفة البرمجة 1', 'مستعمل', 'جديد', 'S/N AC-778', $name] as $needle) {
        expect(str_contains($text, $needle))->toBeTrue("§5: the .docx lacks «{$needle}»");
    }
    expect(preg_match('/\d\s*(مستعمل|جديد|تالف)\s*\+/u', $text))->toBe(0, '§5: mixed conditions are printed in one row');
    $signedAt = (string) DB::table('inventory_counts')->where('id', $count)->value('signed_at');
    expect(str_contains($text, substr($signedAt, 0, 10)))->toBeTrue('§5: the signing date is not printed');

    $pdf = rcFile($this->w, $count, 'pdf');
    expect($pdf->status())->toBe(200)->and(str_starts_with((string) $pdf->getContent(), '%PDF'))->toBeTrue('§5: the PDF output is not a PDF');
    $this->travel(6)->minutes();
    $link = rmCall($this->w->hr, 'GET', "/api/v1/inventory-counts/{$count}/pdf-link")->json('data.url');
    $this->travel(6)->minutes();
    app('auth')->forgetGuards();
    expect($this->get((string) $link)->status())->toBeIn([403, 410], '§5: a 6-minute-old signed link still opens');
});
