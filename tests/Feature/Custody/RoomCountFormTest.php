<?php

declare(strict_types=1);

/*
 * Room counts (RM-R6, RM-R7, the room form): edge cases around the security spec RoomCountTest. Uses the rooms support
 * (rmWorld: IT room; the storekeeper counts and signs).
 */

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Security/Rooms/RoomsSupport.php';

function rcfOpen(stdClass $w, array $schedule): void
{
    rmCall($w->hr, 'POST', '/api/v1/inventory-schedules', [...$schedule, 'frequency' => 'monthly', 'next_due_on' => now()->toDateString()])->assertCreated();
    app(ProcessInventoryCounts::class)->handle();
}

function rcfDocx(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'rcf').'.docx';
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($path);

    return $xml;
}

function rcfFile(stdClass $w, string $count, string $kind): string
{
    $url = (string) rmCall($w->hr, 'GET', "/api/v1/inventory-counts/{$count}/{$kind}-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();

    return (string) test()->get($url)->assertOk()->getContent();
}

beforeEach(function () {
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة الاختبار']);
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي']);
    rmRegister($this->w->hr, $this->room, [['item_id' => $this->chair->id, 'quantity' => 4, 'condition' => 'used']])->assertCreated();
    rcfOpen($this->w, ['room_id' => $this->room]);
    $this->count = (string) DB::table('inventory_counts')->where('room_id', $this->room)->value('id');
    $this->line = (string) DB::table('inventory_count_lines')->where('inventory_count_id', $this->count)->value('id');
});

it('opens room lines pre-filled with the recorded quantity and condition', function () {
    $line = DB::table('inventory_count_lines')->where('id', $this->line)->first();
    expect((float) $line->counted_quantity)->toBe(4.0)->and($line->condition)->toBe('used');
});

it('a department schedule still counts the department\'s room-less custody, apart from its rooms', function () {
    makeCustody($this->w->it, '2');
    rcfOpen($this->w, ['department_id' => $this->w->it->id]);
    expect(DB::table('inventory_counts')->where('department_id', $this->w->it->id)->whereNull('room_id')->count())->toBe(1);
});

it('validates condition splits: sum, values, room counts only', function () {
    $put = fn (array $line) => rmCall($this->w->storekeeper, 'PUT', "/api/v1/inventory-counts/{$this->count}/lines", ['lines' => [['id' => $this->line, ...$line]]]);
    expect($put(['counted_quantity' => '4', 'conditions' => [['condition' => 'used', 'quantity' => '1'], ['condition' => 'new', 'quantity' => '1']]])->status())->toBe(422)
        ->and($put(['counted_quantity' => '4', 'condition' => 'good'])->status())->toBe(422)
        ->and($put(['counted_quantity' => '4', 'conditions' => [['condition' => 'used', 'quantity' => '2'], ['condition' => 'used', 'quantity' => '2']]])->status())->toBe(422);
    // re-saving replaces the parts
    $put(['counted_quantity' => '4', 'conditions' => [['condition' => 'used', 'quantity' => '3'], ['condition' => 'damaged', 'quantity' => '1']]])->assertOk();
    $put(['counted_quantity' => '4', 'condition' => 'damaged'])->assertOk();
    expect(DB::table('inventory_count_lines')->where('inventory_count_id', $this->count)->pluck('condition')->all())->toBe(['damaged']);

    $record = makeCustody($this->w->ops, '1');
    rcfOpen($this->w, ['department_id' => $this->w->ops->id]);
    $plain = DB::table('inventory_counts')->where('department_id', $this->w->ops->id)->whereNull('room_id')->value('id');
    $plainLine = DB::table('inventory_count_lines')->where('inventory_count_id', $plain)->where('custody_record_id', $record->id)->value('id');
    expect(rmCall($this->w->storekeeper, 'PUT', "/api/v1/inventory-counts/{$plain}/lines", ['lines' => [['id' => $plainLine, 'counted_quantity' => '1',
        'conditions' => [['condition' => 'new', 'quantity' => '0.5'], ['condition' => 'used', 'quantity' => '0.5']]]]])->status())->toBe(422);
});

it('wrong passwords are throttled (429 after 5 a minute)', function () {
    foreach (range(1, 5) as $_) {
        expect(rmCall($this->w->storekeeper, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'nope'])->status())->toBe(422);
    }
    expect(rmCall($this->w->storekeeper, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'password1'])->status())->toBe(429);
});

it('V38: a condition change and a quantity difference are recorded, never applied to custody', function () {
    $other = StoreItem::factory()->returnable()->create(['name_ar' => 'طاولة']);
    rmRegister($this->w->hr, $this->room, [['item_id' => $other->id, 'quantity' => 2, 'condition' => 'new']])->assertCreated();
    // The table was registered after the count opened: it is not in this count.
    rmCall($this->w->storekeeper, 'PUT', "/api/v1/inventory-counts/{$this->count}/lines", ['lines' => [['id' => $this->line, 'counted_quantity' => '4', 'condition' => 'damaged']]])->assertOk();
    rmCall($this->w->storekeeper, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'password1'])->assertOk();
    rmCall($this->w->hr, 'POST', "/api/v1/inventory-counts/{$this->count}/review", [])->assertStatus(410);
    expect(CustodyRecord::query()->where('room_id', $this->room)->where('item_id', $this->chair->id)->pluck('condition')->map->value->all())->not->toContain('damaged');

    rcfOpen($this->w, ['room_id' => $this->room]);
    $count = (string) DB::table('inventory_counts')->where('room_id', $this->room)->where('status', 'open')->value('id');
    $lines = DB::table('inventory_count_lines')->where('inventory_count_id', $count)->get();
    $body = $lines->map(fn ($l): array => ['id' => $l->id, 'counted_quantity' => '1', 'condition' => null])->all();
    rmCall($this->w->storekeeper, 'PUT', "/api/v1/inventory-counts/{$count}/lines", ['lines' => $body])->assertOk();
    rmCall($this->w->storekeeper, 'POST', "/api/v1/inventory-counts/{$count}/submit", ['password' => 'password1'])->assertOk();
    expect(rmCall($this->w->hr, 'GET', "/api/v1/inventory-counts/{$count}")->json('data.discrepancy_count'))->toBe(2);
    expect(CustodyRecord::query()->where('room_id', $this->room)->orderBy('item_id')->pluck('quantity')->map(fn ($q): float => (float) $q)->sort()->values()->all())->toBe([2.0, 4.0]);
});

it('lists room counts to the room\'s viewers only (HR, the storekeeper, the department head); the head\'s parent does not see them', function () {
    $ids = fn ($u): array => collect(rmCall($u, 'GET', '/api/v1/inventory-counts')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids($this->w->storekeeper))->toContain($this->count)
        ->and($ids($this->w->colleague))->not->toContain($this->count)
        ->and($ids($this->w->manager))->toContain($this->count)
        ->and($ids($this->w->topManager))->not->toContain($this->count)
        ->and($ids($this->w->employee))->not->toContain($this->count);
    expect(rmCall($this->w->topManager, 'GET', "/api/v1/inventory-counts/{$this->count}")->status())->toBe(404);
});

it('prints the unsigned form with items only, on A4, and a serial unit\'s serial', function () {
    $xml = rcfDocx(rcfFile($this->w, $this->count, 'docx'));
    expect($xml)->toContain('w:w="11906"')->toContain('w:h="16838"')->toContain('كرسي')->toContain('غرفة الاختبار / ')
        ->not->toContain('مستعمل')
        ->not->toContain((string) $this->w->storekeeper->employee->full_name_ar);
    expect(str_starts_with(rcfFile($this->w, $this->count, 'pdf'), '%PDF'))->toBeTrue();
});

it('form links: 404 for a room-less count; the signed file is refused once the requester no longer sees the room', function () {
    makeCustody($this->w->it, '2');
    rcfOpen($this->w, ['department_id' => $this->w->it->id]);
    $plain = (string) DB::table('inventory_counts')->where('department_id', $this->w->it->id)->whereNull('room_id')->value('id');
    expect(rmCall($this->w->hr, 'GET', "/api/v1/inventory-counts/{$plain}/pdf-link")->status())->toBe(404);

    $url = (string) rmCall($this->w->manager, 'GET', "/api/v1/inventory-counts/{$this->count}/docx-link")->assertOk()->json('data.url');
    // The head is replaced: the old head no longer sees the room.
    DB::table('departments')->where('id', $this->w->it->id)->update(['manager_employee_id' => $this->w->opsHead->employee_id]);
    app('auth')->forgetGuards();
    expect($this->get($url)->status())->toBe(403);
    expect(DB::table('custody_records')->where('holder_type', HolderType::Department->value)->where('room_id', $this->room)->count())->toBe(1);
});

it('sends the due notice and reminders of room and room-less counts to HR and the storekeeper, not to heads', function () {
    $notices = fn ($u, string $type): int => DB::table('notifications')->where('notifiable_id', $u->id)->where('type', $type)
        ->where('data->subject_id', $this->count)->count();
    expect($notices($this->w->storekeeper, 'custody.count_due'))->toBe(1)
        ->and($notices($this->w->manager, 'custody.count_due'))->toBe(0);

    $this->travel(1)->days();
    app(ProcessInventoryCounts::class)->handle();
    expect($notices($this->w->storekeeper, 'custody.count_reminder'))->toBe(1)
        ->and($notices($this->w->manager, 'custody.count_reminder'))->toBe(0);

    makeCustody($this->w->ops, '1');
    rcfOpen($this->w, ['department_id' => $this->w->ops->id]);
    $plain = (string) DB::table('inventory_counts')->where('department_id', $this->w->ops->id)->whereNull('room_id')->value('id');
    expect(DB::table('notifications')->where('notifiable_id', $this->w->storekeeper->id)->where('type', 'custody.count_due')->where('data->subject_id', $plain)->count())->toBe(1)
        ->and(DB::table('notifications')->where('notifiable_id', $this->w->opsHead->id)->where('type', 'custody.count_due')->where('data->subject_id', $plain)->count())->toBe(0);
});
