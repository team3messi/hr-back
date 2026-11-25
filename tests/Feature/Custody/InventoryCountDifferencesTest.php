<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Security/Rooms/RoomsSupport.php';

/*
| V38: a count only RECORDS and REPORTS differences. At submit `has_differences` is set, the lines keep expected /
| counted / difference, HR (inventory.manage, never whoever counted) is notified, and the room form shows a differences
| column and summary. A count never changes stock or custody.
*/

function icdOpen(stdClass $w, array $schedule): void
{
    rmCall($w->hr, 'POST', '/api/v1/inventory-schedules', [...$schedule, 'frequency' => 'monthly', 'next_due_on' => now()->toDateString()])->assertCreated();
    app(ProcessInventoryCounts::class)->handle();
}

/** Everything a count could change: custody records, stock levels and movements. */
function icdSnapshot(): string
{
    return json_encode([
        DB::table('custody_records')->orderBy('id')->get(),
        DB::table('store_items')->orderBy('id')->get(),
        DB::table('stock_movements')->orderBy('id')->get(),
        DB::table('store_item_units')->orderBy('id')->get(),
    ]) ?: '';
}

/** @return list<string> the notification kinds of a user */
function icdKinds(User $u): array
{
    return DB::table('notifications')->where('notifiable_id', $u->id)->pluck('type')->all();
}

function icdDocx(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'icd').'.docx';
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($path);

    return $xml;
}

beforeEach(function () {
    $this->w = rmWorld();
    $this->room = rmRoom($this->w->hr, $this->w->it, ['name_ar' => 'غرفة الاختبار', 'responsible_employee_id' => $this->w->colleague->employee_id]);
    $chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي']);
    rmRegister($this->w->hr, $this->room, [['item_id' => $chair->id, 'quantity' => 4, 'condition' => 'used']])->assertCreated();
    icdOpen($this->w, ['room_id' => $this->room]);
    $this->count = (string) DB::table('inventory_counts')->where('room_id', $this->room)->value('id');
    $this->line = (string) DB::table('inventory_count_lines')->where('inventory_count_id', $this->count)->value('id');
});

it('records and reports a room count\'s differences, tells HR (never the signer), and changes no stock or custody', function () {
    rmCall($this->w->colleague, 'PUT', "/api/v1/inventory-counts/{$this->count}/lines", ['lines' => [['id' => $this->line, 'counted_quantity' => '3', 'condition' => 'damaged']]])->assertOk();
    $before = icdSnapshot();

    rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'password1'])->assertOk();

    expect(icdSnapshot())->toBe($before) // a count never changes stock or custody
        ->and(DB::table('inventory_counts')->where('id', $this->count)->value('has_differences'))->toBeTrue();

    $line = collect((array) rmCall($this->w->hr, 'GET', "/api/v1/inventory-counts/{$this->count}")->assertOk()->json('data.lines'))->firstWhere('id', $this->line);
    expect((float) $line['expected_quantity'])->toBe(4.0)
        ->and((float) $line['counted_quantity'])->toBe(3.0)
        ->and((float) $line['difference'])->toBe(-1.0);

    expect(icdKinds($this->w->hr))->toContain('custody.room_count_differences')
        ->and(icdKinds($this->w->colleague))->not->toContain('custody.room_count_differences');
});

it('flags nothing and tells nobody when the room count matches the records', function () {
    rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'password1'])->assertOk();

    expect(DB::table('inventory_counts')->where('id', $this->count)->value('has_differences'))->toBeFalse()
        ->and(DB::table('notifications')->where('type', 'custody.room_count_differences')->count())->toBe(0);
});

it('records a department count\'s differences, tells HR (never the counter), and changes no stock or custody', function () {
    makeCustody($this->w->it, '2');
    icdOpen($this->w, ['department_id' => $this->w->it->id]);
    $count = (string) DB::table('inventory_counts')->where('department_id', $this->w->it->id)->whereNull('room_id')->value('id');
    $lines = DB::table('inventory_count_lines')->where('inventory_count_id', $count)->pluck('id')->all();
    $counter = $this->w->manager;

    rmCall($counter, 'PUT', "/api/v1/inventory-counts/{$count}/lines", ['lines' => array_map(fn (string $id): array => ['id' => $id, 'counted_quantity' => '1'], $lines)])->assertOk();
    $before = icdSnapshot();
    rmCall($counter, 'POST', "/api/v1/inventory-counts/{$count}/submit", [])->assertOk();

    expect(icdSnapshot())->toBe($before)
        ->and(DB::table('inventory_counts')->where('id', $count)->value('has_differences'))->toBeTrue()
        ->and(icdKinds($this->w->hr))->toContain('custody.count_differences')
        ->and(icdKinds($counter))->not->toContain('custody.count_differences');
});

it('prints the differences column and summary on the signed room form (Word and PDF)', function () {
    rmCall($this->w->colleague, 'PUT', "/api/v1/inventory-counts/{$this->count}/lines", ['lines' => [['id' => $this->line, 'counted_quantity' => '3', 'condition' => 'used']]])->assertOk();
    rmCall($this->w->colleague, 'POST', "/api/v1/inventory-counts/{$this->count}/submit", ['password' => 'password1'])->assertOk();

    $file = function (string $kind): string {
        $url = (string) rmCall($this->w->hr, 'GET', "/api/v1/inventory-counts/{$this->count}/{$kind}-link")->assertOk()->json('data.url');
        app('auth')->forgetGuards();

        return (string) $this->get($url)->assertOk()->getContent();
    };

    $xml = icdDocx($file('docx'));
    expect($xml)->toContain('الفرق')->toContain('-1')->toContain('عدد المواد التي فيها فروقات: 1')
        ->and(substr_count($xml, '<w:gridCol '))->toBe(5)
        ->and(str_starts_with($file('pdf'), '%PDF'))->toBeTrue();
});
