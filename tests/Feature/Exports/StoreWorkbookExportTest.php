<?php

declare(strict_types=1);

/*
 * D8 (docs/STORE_IMPORT_PLAN.md §1): the `store_workbook` export: the import's two-sheet layout, computed columns,
 * store.import holders only, xlsx only, no filters, re-checked at download.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\StockLedger;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 2).'/Security/StoreImport/StoreImportSupport.php';
require_once dirname(__DIR__, 2).'/Security/Exports/ExportsSupport.php';

/** @return array<string, list<array<string, mixed>>> sheet → rows keyed by header */
function swbRead(string $path): array
{
    $reader = new Reader(new Options(SHOULD_FORMAT_DATES: false));
    $reader->open($path);
    $out = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        $head = null;
        foreach ($sheet->getRowIterator() as $row) {
            $cells = $row->toArray();
            if ($head === null) {
                $head = array_map('strval', $cells);
                $out[$sheet->getName()] = [];

                continue;
            }
            $out[$sheet->getName()][] = array_combine($head, array_pad($cells, count($head), null));
        }
    }
    $reader->close();

    return $out;
}

function swbLedger(StoreItem $item, StockMovementType $type, string $qty): void
{
    DB::transaction(fn () => app(StockLedger::class)->post($item, $type, $qty, null));
}

function swbHandover(User $by, array $body): void
{
    Sanctum::actingAs($by);
    test()->postJson('/api/v1/handovers', ['reason' => 'Kit', ...$body])->assertCreated();
}

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = siWorld();
    $category = StoreCategory::query()->create(['name_ar' => 'قرطاسية', 'name_en' => 'Stationery', 'is_active' => true]);
    $this->paper = StoreItem::factory()->create(['name_ar' => 'ورق', 'category_id' => $category->id, 'unit' => StoreUnit::Ream, 'min_stock' => '4', 'description' => 'A4']);
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي']);
    $this->travelTo('2026-11-02 09:00:00');
    stStock($this->paper, '20');
    stStock($this->chair, '10');
    $this->travelTo('2026-11-20 10:00:00');
});

it('writes both sheets with the exact import headers, computed columns and the shared words', function () {
    swbHandover($this->s['keeper'], ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'notes' => 'first',
        'lines' => [['item_id' => $this->chair->id, 'quantity' => 3], ['item_id' => $this->paper->id, 'quantity' => 5]]]);
    swbHandover($this->s['keeper'], ['recipient_type' => 'department', 'recipient_id' => $this->s['department']->id,
        'received_by_employee_id' => $this->s['manager']->id, 'lines' => [['item_id' => $this->chair->id, 'quantity' => 1]]]);
    swbLedger($this->chair, StockMovementType::Return, '1');      // net handed over 3
    swbLedger($this->chair, StockMovementType::WriteOff, '2');    // shows only in المتبقي
    swbLedger($this->paper, StockMovementType::AdjustmentIn, '2'); // counts as inbound

    $sheets = swbRead(expDownload($this->s['hr'], expRun($this->s['hr'], 'store_workbook', [])));
    expect(array_keys($sheets))->toBe([SI_ITEMS, SI_HANDOVERS]);

    $items = collect($sheets[SI_ITEMS])->keyBy('اسم المادة');
    expect(array_keys($items->first()))->toBe(SI_ITEM_HEADERS);
    $chair = $items['كرسي'];
    expect((float) $chair['الكمية الداخلة للمخزن'])->toBe(10.0)
        ->and((float) $chair['مجموع الكمية المسلّمة'])->toBe(3.0)
        ->and((float) $chair['العدد المتبقي'])->toBe(5.0)
        ->and($chair['النوع'])->toBe('مستردة')
        ->and($chair['تتبع الأرقام التسلسلية'])->toBe('لا');
    $paper = $items['ورق'];
    expect((float) $paper['الكمية الداخلة للمخزن'])->toBe(22.0)
        ->and((float) $paper['العدد المتبقي'])->toBe(17.0)
        ->and($paper['ملاحظات'])->toBe('A4')
        ->and($paper['الفئة'])->toBe('قرطاسية')
        ->and($paper['الوحدة'])->toBe('رزمة ورق')
        ->and($paper['النوع'])->toBe('مستهلكة')
        ->and((float) $paper['الحد الأدنى'])->toBe(4.0)
        ->and($paper['تاريخ الإدخال'])->toBeInstanceOf(DateTimeInterface::class)
        ->and($paper['تاريخ الإدخال']->format('Y-m-d'))->toBe('2026-11-02');

    $rows = $sheets[SI_HANDOVERS];
    expect(array_keys($rows[0]))->toBe(SI_HANDOVER_HEADERS)->and($rows)->toHaveCount(3);
    $numbers = DB::table('handovers')->orderBy('number')->pluck('number')->all();
    expect($rows[0]['رقم التسليم'])->toBe($numbers[0])->toMatch('/^HO-\d{4}-\d{4}$/')
        ->and($rows[1]['رقم التسليم'])->toBe($numbers[0]) // one row per line, same record number
        ->and($rows[0]['اسم المستلم'])->toBe($this->s['employee']->full_name_ar)
        ->and($rows[0]['الرقم الوظيفي'])->toBe($this->s['employee']->employee_number)
        ->and($rows[0]['القسم'])->toBe($this->s['department']->name_ar)
        ->and($rows[0]['ملاحظات'])->toBe('first')
        ->and(in_array($rows[0]['التوقيع'], [null, ''], true))->toBeTrue()
        ->and($rows[0]['تاريخ التسليم']->format('Y-m-d'))->toBe('2026-11-20');
    expect($rows[2]['رقم التسليم'])->toBe($numbers[1])
        ->and(in_array($rows[2]['اسم المستلم'], [null, ''], true))->toBeTrue('department custody names no employee')
        ->and($rows[2]['القسم'])->toBe($this->s['department']->name_ar);
});

it('is xlsx only, takes no filters, is offered in the catalog to store.import holders only, and is audited', function () {
    expect(expPost($this->s['keeper'], 'store_workbook', [], 'pdf')->status())->toBe(422)
        ->and(expPost($this->s['keeper'], 'store_workbook', ['department_id' => $this->s['department']->id])->status())->toBe(422);

    $catalog = fn (User $u) => collect((function () use ($u) {
        Sanctum::actingAs($u);

        return test()->getJson('/api/v1/exports/catalog')->assertOk()->json('data');
    })())->firstWhere('key', 'store_workbook');
    expect($catalog($this->s['keeper']))->toMatchArray(['kind' => 'workbook', 'formats' => ['xlsx'], 'required_filters' => []])
        ->and($catalog($this->s['user']))->toBeNull()
        ->and($catalog($this->s['managerUser']))->toBeNull();

    $id = expRun($this->s['keeper'], 'store_workbook', []);
    expect(DB::table('audit_logs')->where('subject_id', $id)->pluck('action')->all())
        ->toContain('export.requested')->toContain('export.completed');
});

it('refuses the download once the requester lost store.import', function () {
    $id = expRun($this->s['keeper'], 'store_workbook', []);
    $url = expLinkUrl(expLink($this->s['keeper'], $id));
    SpatieRole::findByName('storekeeper', 'web')->revokePermissionTo('store.import');
    app()->make(PermissionRegistrar::class)->forgetCachedPermissions();
    expect(expFetch($url)->status())->toBe(403);
});
