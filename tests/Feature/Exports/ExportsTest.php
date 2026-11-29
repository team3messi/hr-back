<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Exports\Actions\ExpireExports;
use Modules\Exports\Actions\RunExport;
use Modules\Exports\Enums\ExportStatus;
use Modules\Exports\Models\Export;
use Modules\Exports\Services\CellValue;
use Modules\Exports\Services\RowFlattener;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

function exportAs($user, string $list, array $filters = [], string $format = 'xlsx')
{
    Sanctum::actingAs($user);

    return test()->postJson('/api/v1/exports', ['list' => $list, 'format' => $format, 'filters' => (object) $filters]);
}

it('builds an HR employees export as xlsx and pdf, lists it to the requester only', function (string $format) {
    $id = exportAs($this->w->hr, 'employees', [], $format)->assertStatus(202)->assertJsonPath('data.status', 'queued')->json('data.id');

    $export = Export::query()->findOrFail($id);
    expect($export->status)->toBe(ExportStatus::Done)
        ->and($export->row_count)->toBeGreaterThan(5)
        ->and(Storage::disk('local')->exists((string) $export->file_path))->toBeTrue()
        ->and($export->file_path)->toEndWith(".{$format}");

    Sanctum::actingAs($this->w->hr);
    $this->getJson('/api/v1/exports')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.format', $format);
    $url = $this->getJson("/api/v1/exports/{$id}/download-link")->assertOk()->json('data.url');
    $file = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect((string) $file->headers->get('Content-Disposition'))->toContain('export-employees-20261122-');

    Sanctum::actingAs($this->w->admin);
    $this->getJson('/api/v1/exports')->assertOk()->assertJsonCount(0, 'data');
})->with(['xlsx', 'pdf']);

it('validates the request: unknown list or format, bad filter shapes, a record filter that is not a uuid', function () {
    exportAs($this->w->hr, 'nope')->assertUnprocessable()->assertJsonValidationErrors('list');
    exportAs($this->w->hr, 'employees', [], 'csv')->assertUnprocessable()->assertJsonValidationErrors('format');
    exportAs($this->w->hr, 'employees', ['Bad-Key' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('filters');
    exportAs($this->w->hr, 'employees', ['search' => ['a' => 'b']])->assertUnprocessable()->assertJsonValidationErrors('filters.search');
    exportAs($this->w->hr, 'custody_employee')->assertUnprocessable()->assertJsonValidationErrors('filters.employee_id');
    exportAs($this->w->hr, 'custody_employee', ['employee_id' => '../x'])->assertUnprocessable()->assertJsonValidationErrors('filters.employee_id');
    expect(Export::query()->count())->toBe(0);
});

it('returns the list\'s own validation errors under filters.*', function () {
    exportAs($this->w->hr, 'attendance_monthly', ['department_id' => $this->w->it->id, 'year' => 'x', 'month' => 11])
        ->assertUnprocessable()->assertJsonValidationErrors('filters.year');
});

it('fails the export at run time when the requester lost the list (M-12)', function () {
    $export = Export::query()->create(['user_id' => $this->w->employee->id, 'list_key' => 'employees', 'format' => 'xlsx', 'filters' => [], 'status' => ExportStatus::Queued]);
    app(RunExport::class)->handle($export, 'ar');

    expect($export->refresh()->status)->toBe(ExportStatus::Failed)
        ->and($export->error_code)->toBe('forbidden')
        ->and($export->file_path)->toBeNull();
});

it('expires files after 24 hours and keeps the row', function () {
    $id = exportAs($this->w->hr, 'employees')->assertStatus(202)->json('data.id');
    $path = (string) Export::query()->findOrFail($id)->file_path;

    $this->travel(23)->hours();
    expect(app(ExpireExports::class)->handle())->toBe(0);
    $this->travel(2)->hours();
    expect(app(ExpireExports::class)->handle())->toBe(1)
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(Export::query()->findOrFail($id)->status)->toBe(ExportStatus::Expired);
    $this->artisan('exports:expire')->assertSuccessful();
});

it('offers the catalog by what each viewer may open', function () {
    Sanctum::actingAs($this->w->hr);
    $hr = collect($this->getJson('/api/v1/exports/catalog')->assertOk()->json('data'))->pluck('key')->all();
    Sanctum::actingAs($this->w->sysadmin);
    $sa = collect($this->getJson('/api/v1/exports/catalog')->assertOk()->json('data'))->pluck('key')->all();

    expect($hr)->toContain('employees')->not->toContain('report_complaint_counts')
        ->and($sa)->toBe([]);
});

it('flattens nested objects to a.b columns and nested lists to one row per item, without abilities', function () {
    $rows = app(RowFlattener::class)->flatten([
        'id' => 'e1', 'abilities' => ['x' => true], 'employee' => ['name' => 'A', 'tags' => ['p', 'q']],
        'balances' => [['type' => 'annual', 'left' => 3], ['type' => 'sick', 'left' => 1]],
    ]);

    expect($rows)->toBe([
        ['id' => 'e1', 'employee.name' => 'A', 'employee.tags' => 'p, q', 'balances.type' => 'annual', 'balances.left' => 3],
        ['id' => 'e1', 'employee.name' => 'A', 'employee.tags' => 'p, q', 'balances.type' => 'sick', 'balances.left' => 1],
    ]);
});

it('types cells: decimals and dates typed, ids and digit strings text, formula-like text quoted', function () {
    expect(CellValue::of('1500000.00')->kind)->toBe('number')
        ->and(CellValue::of('0012')->kind)->toBe('text')
        ->and(CellValue::of('2026-11-22')->kind)->toBe('date')
        ->and(CellValue::of('2026-13-40')->kind)->toBe('text')
        ->and(CellValue::of('2026-11-22T10:00:00+03:00')->kind)->toBe('datetime')
        ->and(CellValue::of('=1+1')->value)->toBe("'=1+1")
        ->and(CellValue::of('-5')->value)->toBe("'-5")
        ->and(CellValue::of(true)->kind)->toBe('bool');
});

it('fails an export stuck in running for 30 minutes (timeout) and never revives it', function () {
    $stuck = Export::query()->create(['user_id' => $this->w->hr->id, 'list_key' => 'employees', 'format' => 'xlsx', 'filters' => [], 'status' => ExportStatus::Running]);

    $this->travel(29)->minutes();
    app(ExpireExports::class)->handle();
    expect($stuck->refresh()->status)->toBe(ExportStatus::Running);

    $this->travel(2)->minutes();
    app(ExpireExports::class)->handle();
    expect($stuck->refresh()->status)->toBe(ExportStatus::Failed)
        ->and($stuck->error_code)->toBe('timeout')
        ->and(app(RunExport::class)->handle($stuck, 'ar'))->toBeFalse()
        ->and($stuck->refresh()->status)->toBe(ExportStatus::Failed);
});

it('writes only the approved columns in the contracts-ending report', function () {
    $contract = Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-15', 'notes' => 'ZZNOTE']);
    $id = exportAs($this->w->hr, 'report_contracts_ending', ['days' => 60])->assertStatus(202)->json('data.id');
    $export = Export::query()->findOrFail($id);

    $reader = new Reader;
    $reader->open(Storage::disk('local')->path((string) $export->file_path));
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = array_map(fn ($c) => $c->getValue(), $row->cells);
        }
    }
    $reader->close();

    expect($export->row_count)->toBe(1)
        ->and(count($rows[0]))->toBe(8)
        ->and(json_encode($rows, JSON_UNESCAPED_UNICODE))->not->toContain('ZZNOTE')
        ->and(Storage::disk('local')->get($export->file_path.'.keys'))->toBe(json_encode([$contract->id])); // the source rows' own ids
});

it('asks for a department when exporting attendance, instead of refusing with 403', function () {
    $catalog = collect(tap(Sanctum::actingAs($this->w->hr), fn () => null) ? test()->getJson('/api/v1/exports/catalog')->assertOk()->json('data') : []);
    expect($catalog->firstWhere('key', 'attendance_daily')['required_filters'] ?? null)->toBe(['department_id'])
        ->and($catalog->firstWhere('key', 'attendance_monthly')['required_filters'] ?? null)->toBe(['department_id']);

    exportAs($this->w->hr, 'attendance_daily')->assertUnprocessable()->assertJsonValidationErrors('filters.department_id');
    exportAs($this->w->hr, 'attendance_monthly', ['department_id' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors('filters.department_id');

    $department = $this->w->hr->employee->department_id;
    exportAs($this->w->hr, 'attendance_monthly', ['department_id' => $department, 'year' => 2026, 'month' => 11])->assertStatus(202);
});
