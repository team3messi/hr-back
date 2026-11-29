<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/*
 * V31 (step 2): a JSON export names its columns. `columns` is a top-level list of {key, label} in the same order as
 * every row's cells; the labels follow the request language (the xlsx header titles). `data` stays the list of rows.
 */
beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

function jsonExport($user, string $list, string $language = 'en')
{
    Sanctum::actingAs($user);

    return test()->withHeader('Accept-Language', $language)
        ->postJson('/api/v1/exports', ['list' => $list, 'format' => 'json', 'filters' => (object) []]);
}

it('answers the columns with keys and labels, one per cell, in row order', function () {
    $response = jsonExport($this->w->hr, 'employees')->assertOk();
    $columns = $response->json('columns');
    $rows = $response->json('data');

    expect($rows)->not->toBeEmpty()
        ->and($columns)->toBeArray()->not->toBeEmpty()
        ->and(collect($rows)->every(fn (array $row): bool => count($row) === count($columns)))->toBeTrue();

    foreach ($columns as $column) {
        expect(array_keys($column))->toBe(['key', 'label'])->and($column['key'])->toBeString()->and($column['label'])->toBeString();
    }

    $keys = array_column($columns, 'key');
    $number = array_search('employee_number', $keys, true);
    expect($number)->toBeInt()
        ->and($columns[$number]['label'])->toBe(__('exports.columns.employee_number', [], 'en'))
        ->and(collect($rows)->pluck($number)->filter()->all())->not->toBeEmpty();
});

it('labels the same columns in Arabic when asked, keeping keys and order', function () {
    $en = jsonExport($this->w->hr, 'employees')->assertOk()->json('columns');
    $ar = jsonExport($this->w->hr, 'employees', 'ar')->assertOk()->json('columns');

    expect(array_column($ar, 'key'))->toBe(array_column($en, 'key'));
    $i = array_search('employee_number', array_column($ar, 'key'), true);
    expect($ar[$i]['label'])->toBe(__('exports.columns.employee_number', [], 'ar'))
        ->and($ar[$i]['label'])->not->toBe($en[$i]['label']);
});

it('exports every V50 list as JSON for HR with the same column count in each row, or keeps it out of the catalog', function () {
    Sanctum::actingAs($this->w->hr);
    $catalog = collect(test()->getJson('/api/v1/exports/catalog')->assertOk()->json('data'))->pluck('key')->all();
    $v50 = ['trainings', 'warnings', 'memos', 'circulars', 'thank_you_letters', 'fault_reports', 'administrative_needs', 'termination_requests',
        'clearances', 'contract_renewals', 'evaluations', 'store_items', 'handovers', 'custody_records', 'custody_returns', 'inventory_counts',
        'holidays', 'departments'];

    fwrite(STDERR, 'V50 in the HR catalog: '.implode(',', array_intersect($v50, $catalog)).' | missing: '.implode(',', array_diff($v50, $catalog)).PHP_EOL);
    expect(array_intersect($v50, $catalog))->not->toBeEmpty();

    foreach (array_intersect($v50, $catalog) as $list) {
        Cache::flush(); // the 5-per-10-minutes export limit is not under test here
        $r = jsonExport($this->w->hr, $list)->assertOk();
        $columns = $r->json('columns');
        expect($columns)->toBeArray()->and(collect($r->json('data'))->every(fn (array $row): bool => count($row) === count($columns)))->toBeTrue("{$list} rows match its columns");
    }
});
