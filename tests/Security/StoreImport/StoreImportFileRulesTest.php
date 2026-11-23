<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decisions the file rules + SI-D9 + §3 step 4, FULL tier, security review, 2026-11-23). Target: tests/Security/StoreImport/.
 * Written from the approved plan only (not from the implementation). Contract picks: see StoreImportSupport.php.
 * - `.xlsx` only, by CONTENT: a text file, a CSV or a plain zip named .xlsx → 422, nothing stored;
 * - size and row limits come from SETTINGS (store_import_max_mb, store_import_max_rows): above them → 422, nothing stored;
 * - formulas are never evaluated or stored as text: a formula cell with a cached value imports that value; a formula
 * cell without a value is a ROW ERROR; no stored field ever starts with the formula text;
 * - the file lives on the private disk only, and is deleted after apply or after expiry (store:imports-prune);
 * - the preview expires 30 minutes after it is ready: a later confirm writes nothing.
 * Tagged: fails today (no routes).
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Shared\Services\Settings;
use OpenSpout\Common\Entity\Cell\FormulaCell;

require_once __DIR__.'/StoreImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    Storage::fake('public');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = siWorld();
});

it('STORE-IMPORT (file): only a real .xlsx is accepted, by content; a disguised file is 422 and nothing is stored', function () {
    expect(siUpload($this->s['keeper'], siXlsx([siItem('ورق A4', 5)]))->status())->toBe(202, 'setup: a real workbook is refused');
    $before = [DB::table('store_imports')->count(), count(Storage::disk('local')->allFiles())];
    $text = tempnam(sys_get_temp_dir(), 'si');
    file_put_contents($text, "اسم المادة,الكمية\nورق,5\n");
    $zip = tempnam(sys_get_temp_dir(), 'si');
    $z = new ZipArchive;
    $z->open($zip, ZipArchive::OVERWRITE);
    $z->addFromString('readme.txt', 'not a workbook');
    $z->close();
    foreach (['a CSV named .xlsx' => $text, 'a plain zip named .xlsx' => $zip] as $what => $path) {
        expect(siUpload($this->s['keeper'], $path)->status())->toBe(422, "STORE-IMPORT: {$what} is accepted");
    }
    expect(siUpload($this->s['keeper'], siXlsx([siItem('ورق A4', 5)]), false, 'store.csv')->status())->toBe(422, 'STORE-IMPORT: a .csv name is accepted');
    expect([DB::table('store_imports')->count(), count(Storage::disk('local')->allFiles())])->toBe($before, 'STORE-IMPORT: a refused file left a row or a file');
});

it('STORE-IMPORT (file, SI-D9): the row and size limits come from settings; above them → 422 and nothing stored', function () {
    app(Settings::class)->set('store_import_max_rows', 3);
    $rows = array_map(fn (int $i): array => siItem("مادة {$i}", 1), range(1, 4));
    expect(siUpload($this->s['keeper'], siXlsx($rows))->status())->toBe(422, 'STORE-IMPORT: 4 rows pass a 3-row limit');
    expect(siUpload($this->s['keeper'], siXlsx(array_slice($rows, 0, 3)))->status())->toBe(202, 'STORE-IMPORT: 3 rows fail a 3-row limit');

    app(Settings::class)->set('store_import_max_rows', 10000); // only the size limit may refuse the next file
    app(Settings::class)->set('store_import_max_mb', 1);
    // An Excel cell holds at most 32,767 characters: 60 rows of ~30,000 random (incompressible) characters ≈ 1.3 MB zipped.
    $big = array_map(fn (int $i): array => siItem('مادة '.$i, 1, ['ملاحظات' => substr(base64_encode(random_bytes(22500)), 0, 30000)]), range(1, 60));
    $path = siXlsx($big);
    expect(filesize($path))->toBeGreaterThan(1024 * 1024, 'setup: the big workbook is not over 1 MB');
    $before = DB::table('store_imports')->count();
    expect(siUpload($this->s['keeper'], $path)->status())->toBe(422, 'STORE-IMPORT: a file over the size setting is accepted')
        ->and(DB::table('store_imports')->count())->toBe($before);
});

it('STORE-IMPORT (file): a formula with a cached value imports the VALUE; a formula without one is a row error; formula text is never stored', function () {
    $file = siXlsx([
        siItem('حبر', new FormulaCell('=2+3', 5)),                                              // cached 5
        ['اسم المادة' => new FormulaCell('="ورق"&" مقوى"', 'ورق مقوى'), 'الكمية الداخلة للمخزن' => 4], // cached text
        siItem('دبابيس', new FormulaCell('=SUM(Z1:Z9)')),                                        // no cached value
        ['اسم المادة' => new FormulaCell('=HYPERLINK("http://x.test","x")'), 'الكمية الداخلة للمخزن' => 1], // no cached value
    ]);
    $id = siImport($this->s['keeper'], $file);
    expect(siRowStatus($this->s['keeper'], $id, 'items', 4))->toBe('error', 'STORE-IMPORT: a formula without a cached value is not a row error')
        ->and(siRowStatus($this->s['keeper'], $id, 'items', 5))->toBe('error');
    siChoices($this->s['keeper'], $id, [['sheet' => 'items', 'row' => 4, 'skip' => true], ['sheet' => 'items', 'row' => 5, 'skip' => true]]);
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200, 'setup: the import with the error rows skipped cannot be applied');
    expect((string) DB::table('store_items')->where('name_ar', 'حبر')->value('current_stock'))->toStartWith('5')
        ->and(DB::table('store_items')->where('name_ar', 'ورق مقوى')->exists())->toBeTrue('STORE-IMPORT: the cached text was not used');
    $stored = DB::table('store_items')->pluck('name_ar')->merge(DB::table('store_items')->pluck('description'))->merge(DB::table('store_categories')->pluck('name_ar'));
    expect($stored->filter(fn ($v): bool => is_string($v) && (str_starts_with($v, '=') || str_contains($v, 'HYPERLINK') || str_contains($v, 'SUM(')))->values()->all())
        ->toBe([], 'STORE-IMPORT: formula text was stored');
});

it('STORE-IMPORT (file): the file is on the private disk only, deleted after apply; the preview expires after 30 minutes and the sweep deletes its file', function () {
    $applied = siImport($this->s['keeper'], siXlsx([siItem('مشابك', 5)]));
    expect(Storage::disk('local')->allFiles())->not->toBeEmpty('STORE-IMPORT: the upload is not on the private disk')
        ->and(Storage::disk('public')->allFiles())->toBe([], 'STORE-IMPORT: the upload is on the public disk');
    expect(siConfirm($this->s['keeper'], $applied)->status())->toBe(200);
    expect(Storage::disk('local')->allFiles())->toBe([], 'STORE-IMPORT: the file survives the apply');

    $stale = siImport($this->s['keeper'], siXlsx([siItem('أقلام', 7)]));
    $footprint = siFootprint();
    $this->travel(31)->minutes();
    // DECIDED (2026-11-23): an expired preview → 409 {code: "import_expired"} for the uploader (choices too); 404 for
    // anyone else; 404 for everyone once pruned.
    $r = siConfirm($this->s['keeper'], $stale);
    expect($r->status())->toBe(409, "STORE-IMPORT: a 31-minute-old preview answered {$r->status()} to its uploader")
        ->and($r->json('code'))->toBe('import_expired')
        ->and(siChoices($this->s['keeper'], $stale, [['sheet' => 'items', 'row' => 2, 'skip' => true]])->status())->toBe(409)
        ->and(siConfirm($this->s['hr'], $stale)->status())->toBe(404, 'STORE-IMPORT: an expired preview is visible to someone else')
        ->and(siFootprint())->toBe($footprint, 'STORE-IMPORT: an expired preview wrote something');
    Artisan::call('store:imports-prune');
    expect(Storage::disk('local')->allFiles())->toBe([], 'STORE-IMPORT: the expired upload\'s file survives the sweep')
        ->and(siConfirm($this->s['keeper'], $stale)->status())->toBe(404, 'STORE-IMPORT: a pruned import still answers its uploader');
});
