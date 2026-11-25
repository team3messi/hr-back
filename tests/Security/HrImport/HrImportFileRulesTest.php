<?php

declare(strict_types=1);

/*
 * SECURITY SPEC: HR go-live imports, file rules and formulas (owner request, 2026-11-24; FULL tier, security review).
 * Specs first. Contract picks: HrImportSupport.php. The store import's file rules apply (the same as the store import):
 *  - .xlsx by content: a CSV renamed .xlsx, or a .csv file → 422, nothing kept;
 *  - the row limit (setting store_import_max_rows) → 422;
 *  - (c) values only: a formula cell is read as its cached value, a formula without a cached value is a row error, and
 *    no value is ever stored starting with '=' (a text cell "=…" is refused, never stored); a salary given as a
 *    formula is stored as its cached number.
 * Tagged: fails today (no hr-imports routes).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\Settings;
use OpenSpout\Common\Entity\Cell\FormulaCell;

require_once __DIR__.'/HrImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->x = hiWorld();
});

it('HR-IMPORT file: a CSV renamed .xlsx or a .csv file is refused (422), nothing kept', function (string $kind) {
    $x = $this->x;
    $csv = sys_get_temp_dir().'/hi-'.bin2hex(random_bytes(4)).'.xlsx';
    file_put_contents($csv, implode(',', HI_HEADERS[$kind])."\n1,2,3\n");
    $before = hiFootprint();
    $extra = $kind === 'opening-balances' ? ['as_of' => '2026-11-30'] : [];
    expect(hiUpload($x->w->hr, $kind, $csv, $extra)->status())->toBe(422, "HR-IMPORT file {$kind}: a CSV in disguise was accepted");
    hiAs($x->w->hr);
    $r = test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/hr-imports/{$kind}", [
        'file' => new UploadedFile($csv, 'import.csv', 'text/csv', null, true), ...$extra,
    ]);
    expect($r->status())->toBe(422, "HR-IMPORT file {$kind}: a .csv was accepted")
        ->and(hiFootprint())->toBe($before);
})->with(['employees', 'opening-balances', 'contracts']);

it('HR-IMPORT file: the store import\'s row limit applies (422)', function () {
    $x = $this->x;
    app(Settings::class)->set('store_import_max_rows', 3);
    $rows = array_map(fn () => hiEmp('IMP-'.Str::random(6), 'OPS', 'محاسب استيراد'), range(1, 4));
    expect(hiUpload($x->w->hr, 'employees', hiXlsx('employees', $rows))->status())->toBe(422, 'HR-IMPORT file: more rows than the limit were accepted');
});

it('HR-IMPORT (c): a formula is read as its cached value; without one it is a row error; nothing stored starts with =', function () {
    $x = $this->x;
    [$a, $b, $c] = ['IMP-'.Str::random(6), 'IMP-'.Str::random(6), 'IMP-'.Str::random(6)];
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [
        hiEmp($a, 'OPS', 'محاسب استيراد', ['الاسم بالعربية' => new FormulaCell('="اسم "&"محسوب"', 'اسم محسوب')]), // row 2: cached
        hiEmp($b, 'OPS', 'محاسب استيراد', ['الاسم بالعربية' => new FormulaCell('=CONCAT("x","y")')]),         // row 3: no cached value
        hiEmp($c, 'OPS', 'محاسب استيراد', ['الاسم بالعربية' => '=HYPERLINK("http://evil.test","انقر")']),                  // row 4: formula-like text
    ]));
    expect(hiRowStatus($x->w->hr, $id, 2))->toBe('ok', 'HR-IMPORT (c): a formula with a cached value is not read as that value')
        ->and(hiRowStatus($x->w->hr, $id, 3))->toBe('error', 'HR-IMPORT (c): a formula without a cached value is not a row error')
        ->and(hiRowStatus($x->w->hr, $id, 4))->toBe('error', 'HR-IMPORT (c): formula-like text is accepted');
    hiChoices($x->w->hr, $id, [['row' => 3, 'action' => 'skip'], ['row' => 4, 'action' => 'skip']]);
    hiConfirm($x->w->hr, $id);
    expect(Employee::query()->where('full_name_ar', 'like', '=%')->count())->toBe(0, 'HR-IMPORT (c): a value starting with = was stored');

    // Only the cached row, on its own.
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [
        hiEmp($a, 'OPS', 'محاسب استيراد', ['الاسم بالعربية' => new FormulaCell('="اسم "&"محسوب"', 'اسم محسوب')]),
    ]));
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(200)
        ->and(Employee::query()->where('employee_number', $a)->value('full_name_ar'))->toBe('اسم محسوب', 'HR-IMPORT (c): the cached value was not stored')
        ->and(Employee::query()->where('full_name_ar', 'like', '=%')->count())->toBe(0);
});

it('HR-IMPORT (c): a salary given as a formula is stored as its cached number, never as formula text', function () {
    $x = $this->x;
    $emp = $x->w->employee->fresh()->employee;
    $id = hiImport($x->w->hr, 'contracts', hiXlsx('contracts', [hiCon((string) $emp->employee_number, '2027-01-01', '2027-12-31', new FormulaCell('=1000*3', 3000))]));
    expect(hiRowStatus($x->w->hr, $id, 2))->toBe('ok');
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(200);
    $c = Contract::query()->where('employee_id', $emp->id)->where('starts_on', '2027-01-01')->first();
    expect($c)->not->toBeNull()->and((float) $c->salary)->toBe(3000.0);
});
