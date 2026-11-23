<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decisions SI-D8 + the export rule, FULL tier, security review, 2026-11-23). Target: tests/Security/StoreImport/.
 * Written from the approved plan and the decisions (exports) only (not from the implementation). Contract pick: list key `store_workbook`.
 * - a new Exports kind (queued, signed link, audited) for the storekeeper and HR only; everyone else 403;
 * - the same two sheets (رصيد المواد, حركة التسليم) with المسلّمة / المتبقي computed and رقم التسليم;
 * - formula-injection escaping: no text cell starts with = + - @, a tab or a carriage return (it is prefixed with ');
 * - export → re-import is safe: every row is existing (SI-D1 skipped / SI-D2 numbered), so a confirm changes nothing.
 * Tagged: fails today (`store_workbook` is an unknown list: 422).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Store\Models\StoreItem;
use OpenSpout\Reader\XLSX\Reader;

require_once __DIR__.'/StoreImportSupport.php';
require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

/** @return array<string, list<list<mixed>>> sheet name → rows (cell values) */
function swRead(string $path): array
{
    $reader = new Reader;
    $reader->open($path);
    $out = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $out[$sheet->getName()][] = $row->toArray();
        }
    }
    $reader->close();

    return $out;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = siWorld();
    $this->evil = StoreItem::factory()->returnable()->create(['name_ar' => '=HYPERLINK("http://evil.test","x")', 'description' => "@SUM(1)\t+cmd|' /C calc'!A0"]);
    stStock($this->evil, '10');
    $this->plain = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي مكتب']);
    stStock($this->plain, '5');
    siAs($this->s['keeper']);
    $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'Kit', 'lines' => [['item_id' => $this->plain->id, 'quantity' => 2]]])->assertCreated();
});

it('STORE-EXPORT (SI-D8): only the storekeeper and HR may export the store workbook; everyone else 403', function () {
    foreach (['keeper', 'hr'] as $who) {
        expect(expPost($this->s[$who], 'store_workbook', [])->status())->toBe(202, "D8: {$who} cannot export the store workbook");
        $this->travel(11)->minutes();
    }
    foreach (['user', 'managerUser', 'ceo', 'deputy', 'sysadmin', 'outsider'] as $who) {
        expect(expPost($this->s[$who], 'store_workbook', [])->status())->toBe(403, "D8: {$who} may export the store workbook");
    }
});

it('STORE-EXPORT (SI-D8): two sheets with the computed columns and رقم التسليم; every text cell is formula-escaped', function () {
    $sheets = swRead(expDownload($this->s['keeper'], expRun($this->s['keeper'], 'store_workbook', [])));
    expect(array_keys($sheets))->toContain(SI_ITEMS)->toContain(SI_HANDOVERS);
    expect($sheets[SI_HANDOVERS][0])->toContain('رقم التسليم');
    $items = $sheets[SI_ITEMS];
    $head = array_flip(array_map('strval', $items[0]));
    $chair = collect($items)->first(fn (array $r): bool => ($r[$head['اسم المادة']] ?? null) === 'كرسي مكتب');
    expect($chair)->not->toBeNull('D8: the item is not exported');
    expect((float) $chair[$head['العدد المتبقي']])->toBe(3.0, 'D8: المتبقي is not computed')
        ->and((float) $chair[$head['مجموع الكمية المسلّمة']])->toBe(2.0, 'D8: المسلّمة is not computed');
    $bad = [];
    foreach ($sheets as $name => $rows) {
        foreach ($rows as $i => $row) {
            foreach ($row as $cell) {
                if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    $bad[] = "{$name} row {$i}: ".mb_substr($cell, 0, 40);
                }
            }
        }
    }
    expect($bad)->toBe([], "D8: unescaped formula-like cells:\n".implode("\n", $bad));
});

it('STORE-EXPORT (SI-D8): export → re-import is safe: every row is existing and a confirm changes nothing', function () {
    $file = expDownload($this->s['keeper'], expRun($this->s['keeper'], 'store_workbook', []));
    $footprint = siFootprint();
    $id = siImport($this->s['keeper'], $file);
    $statuses = collect(siRows($this->s['keeper'], $id))->pluck('status')->unique()->values()->all();
    expect(array_diff($statuses, ['skipped']))->toBe([], 'D8: a re-imported export has rows that are not skipped: '.json_encode($statuses));
    siConfirm($this->s['keeper'], $id);
    expect(siFootprint())->toBe($footprint, 'D8: re-importing the export changed the store');
});
