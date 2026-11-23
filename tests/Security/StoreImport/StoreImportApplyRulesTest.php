<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decisions SI-D1, SI-D2, SI-D5, SI-D6, SI-D9 + §3 step 4, FULL tier, security review, 2026-11-23).
 * Target: tests/Security/StoreImport/. Written from the approved plan only (not from the implementation). Contract picks: StoreImportSupport.php.
 * - SI-D1: re-import NEVER changes stock (an existing item with a quantity → skipped); with update_details only the
 * descriptive fields change (category, min_stock, notes…), audited; track_serials never changes once serials exist;
 * - SI-D2: a handover row with رقم التسليم is existing → skipped, nothing created;
 * - SI-D5: a serial-tracked item's handover row → row error; a consumable's → handover + stock lowered, NO custody;
 * - SI-D6: rows applied OLDEST FIRST; a row taking stock below zero → row error; a future date → row error; an existing
 * item's handover dated before its real opening date → row error; handover / custody carry the file's date, stock
 * movements are recorded on the import day and name the import;
 * - SI-D9: an unknown unit → row error; an unknown category is created (on apply only);
 * - all-or-nothing: a confirm with any error row, or one that fails re-validation (stock changed since the preview),
 * is 422 and writes NOTHING.
 * Tagged: fails today (no routes).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

require_once __DIR__.'/StoreImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-01 09:00:00');
    $this->s = siWorld();
    $this->paper = StoreItem::factory()->create(['name_ar' => 'ورق تصوير', 'min_stock' => '1']); // consumable
    stStock($this->paper, '10');                                                                   // opened 2026-11-01
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي مكتب']);
    stStock($this->chair, '4');
    $this->travelTo('2026-11-20 10:00:00');
    $this->who = (string) $this->s['employee']->full_name_ar;
});

it('STORE-IMPORT (SI-D1): an existing item with a quantity is skipped and stock never changes; update_details changes descriptive fields only (audited)', function () {
    $row = siItem('ورق تصوير', 50, ['الفئة' => 'قرطاسية مستوردة', 'الحد الأدنى' => 3, 'ملاحظات' => 'D1NOTE']);
    $plain = siImport($this->s['keeper'], siXlsx([$row]));
    expect(siRowStatus($this->s['keeper'], $plain, 'items', 2))->toBe('skipped', 'D1: an existing item with a quantity is not skipped');
    expect(siConfirm($this->s['keeper'], $plain)->status())->toBe(200);
    expect((float) $this->paper->fresh()->current_stock)->toBe(10.0, 'D1: re-import changed the stock');

    $detailed = siImport($this->s['keeper'], siXlsx([$row]), true);
    expect(siConfirm($this->s['keeper'], $detailed)->status())->toBe(200);
    $item = $this->paper->fresh();
    expect((float) $item->current_stock)->toBe(10.0, 'D1: update_details changed the stock')
        ->and((float) $item->min_stock)->toBe(3.0, 'D1: update_details did not update min_stock')
        ->and(DB::table('store_categories')->where('id', $item->category_id)->value('name_ar'))->toBe('قرطاسية مستوردة');
    expect(DB::table('audit_logs')->where('subject_id', $item->id)->where('actor_user_id', $this->s['keeper']->id)->exists())
        ->toBeTrue('D1: the details update is not audited');
});

it('STORE-IMPORT (SI-D1): track_serials never changes once serial numbers are recorded', function () {
    $laptop = StoreItem::factory()->returnable()->create(['name_ar' => 'حاسوب محمول', 'track_serials' => true]);
    StoreItemUnit::factory()->create(['item_id' => $laptop->id]);
    $id = siImport($this->s['keeper'], siXlsx([siItem('حاسوب محمول', '', ['تتبع الأرقام التسلسلية' => 'لا'])]), true);
    siConfirm($this->s['keeper'], $id);
    expect($laptop->fresh()->track_serials)->toBeTrue('D1: track_serials was switched off although serials exist');
});

it('STORE-IMPORT (SI-D2): a handover row with رقم التسليم is existing and skipped; nothing is created', function () {
    $footprint = siFootprint();
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('ورق تصوير', 2, $this->who, '', '2026-11-10', 'HO-2026-0042')]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('skipped', 'D2: a numbered handover row is not skipped');
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200)
        ->and(siFootprint())->toBe($footprint, 'D2: a numbered handover row created something');
});

it('STORE-IMPORT (SI-D5): a serial-tracked item row is a row error; a consumable row records the handover and lowers stock with NO custody', function () {
    $laptop = StoreItem::factory()->returnable()->create(['name_ar' => 'حاسوب محمول', 'track_serials' => true]);
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('حاسوب محمول', 1, $this->who), siHo('ورق تصوير', 3, $this->who)]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('error', 'D5: a serial-tracked row is not an error');
    siChoices($this->s['keeper'], $id, [['sheet' => 'handovers', 'row' => 2, 'skip' => true]]);
    $custody = DB::table('custody_records')->count();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200);
    expect((float) $this->paper->fresh()->current_stock)->toBe(7.0, 'D5: the consumable handover did not lower stock')
        ->and(DB::table('custody_records')->count())->toBe($custody, 'D5: a consumable handover opened custody')
        ->and(DB::table('handovers')->count())->toBe(1);
});

it('STORE-IMPORT (SI-D6): oldest first; below zero, a future date and a date before the item\'s opening are row errors', function () {
    $id = siImport($this->s['keeper'], siXlsx(null, [
        siHo('كرسي مكتب', 3, $this->who, '', '2026-11-12'), // row 2: applied SECOND by date → only 1 left → error
        siHo('كرسي مكتب', 3, $this->who, '', '2026-11-05'), // row 3: applied first → ok
        siHo('ورق تصوير', 1, $this->who, '', '2026-11-25'), // row 4: future → error
        siHo('ورق تصوير', 1, $this->who, '', '2026-10-20'), // row 5: before the paper's opening (2026-11-01) → error
    ]));
    expect([2 => siRowStatus($this->s['keeper'], $id, 'handovers', 2), 3 => siRowStatus($this->s['keeper'], $id, 'handovers', 3),
        4 => siRowStatus($this->s['keeper'], $id, 'handovers', 4), 5 => siRowStatus($this->s['keeper'], $id, 'handovers', 5)])
        ->toBe([2 => 'error', 3 => 'ok', 4 => 'error', 5 => 'error'], 'D6: the dated stock rules are not applied');
});

it('STORE-IMPORT (SI-D6): handover and custody carry the file\'s date; stock movements are recorded on the import day and name the import', function () {
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 1, $this->who, '', '2026-11-05')]));
    $movements = DB::table('stock_movements')->pluck('id')->all();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200);
    $handover = DB::table('handovers')->latest('created_at')->first();
    expect(substr((string) ($handover->handed_over_at ?? $handover->created_at), 0, 10))->toBe('2026-11-05', 'D6: the handover does not carry the file\'s date');
    expect(substr((string) DB::table('custody_records')->latest('created_at')->value('opened_at'), 0, 10))->toBe('2026-11-05', 'D6: the custody does not carry the file\'s date');
    $new = DB::table('stock_movements')->whereNotIn('id', $movements)->get();
    expect($new)->not->toBeEmpty()
        ->and($new->every(fn ($m): bool => substr((string) $m->created_at, 0, 10) === '2026-11-20'))->toBeTrue('D6: a stock movement is back-dated')
        ->and($new->every(fn ($m): bool => str_contains((string) json_encode($m), $id)))->toBeTrue('D6: a stock movement does not name the import');
});

it('STORE-IMPORT (all-or-nothing): a confirm with an error row is 422 and writes nothing (no item, category, handover, custody, movement)', function () {
    $footprint = siFootprint();
    $id = siImport($this->s['keeper'], siXlsx(
        [siItem('شريط لاصق', 10, ['الفئة' => 'فئة جديدة D9']), siItem('زيت', 5, ['الوحدة' => 'برميل'])], // row 3: unknown unit
        [siHo('شريط لاصق', 2, $this->who)],
    ));
    expect(siRowStatus($this->s['keeper'], $id, 'items', 3))->toBe('error', 'D9: an unknown unit is not a row error');
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(422, 'all-or-nothing: a confirm with an error row was applied')
        ->and(siFootprint())->toBe($footprint, 'all-or-nothing: a refused confirm wrote something');
});

it('STORE-IMPORT (all-or-nothing): confirm re-validates; stock handed over on screen since the preview makes it 422 and nothing is written', function () {
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 4, $this->who, '', '2026-11-10')]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('ok');
    siAs($this->s['keeper']);
    $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'Screen', 'lines' => [['item_id' => $this->chair->id, 'quantity' => 2]]])->assertCreated();
    $footprint = siFootprint();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(422, 'all-or-nothing: a stale preview was applied below zero')
        ->and(siFootprint())->toBe($footprint);
});
