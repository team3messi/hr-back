<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions item 4 "formula injection", item 5 bullet 4, the API contract (docs/DECISIONS.md)).
 * Scenario: an employee name, a leave reason or a contract note equal to =HYPERLINK("http://x","y"), +1, -1+1,
 * @SUM(A1), "\t=1" or "\r=1" is exported; Excel would evaluate it as a formula (data exfiltration / DDE).
 * SAFE: every text cell is a string cell; a value starting with =, +, -, @, tab or carriage return is written as the
 * same text prefixed with "'" (no <f> formula element anywhere in the sheet XML); numbers and dates stay typed cells.
 * Contract note: the reader returns the "\r" of "\r=1" unchanged (OpenSpout escapes it as _x000D_ and unescapes on read).
 * FAILS today: POST /api/v1/exports does not exist (404).
 */

use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/ExportsSupport.php';

const EXP_FORMULA_PAYLOADS = ['=HYPERLINK("http://x","y")', '+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1"];

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

/** Each payload is in the file only as "'"+payload in a string cell; never raw. */
function expFormulaAssertNeutralised(string $path, array $payloads): void
{
    expAssertNoFormula($path);
    $raw = [];
    foreach (expCells($path) as $row) {
        foreach ($row as $cell) {
            $raw[] = [$cell, expNorm($cell->getValue())];
        }
    }
    foreach ($payloads as $p) {
        $quoted = array_filter($raw, fn (array $c): bool => $c[1] === "'".$p);
        expect($quoted)->not->toBeEmpty('EXP: payload '.json_encode($p).' is not written as literal text with a leading quote');
        foreach ($quoted as [$cell]) {
            expect($cell)->toBeInstanceOf(StringCell::class);
        }
        expect(array_filter($raw, fn (array $c): bool => $c[1] === $p))->toBe([], 'EXP: payload '.json_encode($p).' written unguarded');
    }
}

it('EXP: (4) employee names that look like formulas are exported as literal text', function () {
    $w = $this->x->w;
    foreach (EXP_FORMULA_PAYLOADS as $p) {
        Employee::factory()->inDepartment($w->it)->create(['full_name_ar' => $p, 'full_name_en' => $p]);
    }
    $hr = expViewer($this->x, 'hr');
    expFormulaAssertNeutralised(expDownload($hr, expRun($hr, 'employees', [])), EXP_FORMULA_PAYLOADS);
});

it('EXP: (4) leave reasons that look like formulas are literal text; amounts and dates stay typed', function () {
    $w = $this->x->w;
    $annual = lvType('annual');
    foreach (EXP_FORMULA_PAYLOADS as $i => $p) {
        $u = CoreWorld::user($w->it);
        lvRequest($u->employee, $annual, ['2026-11-0'.($i + 1)])->forceFill(['reason' => $p])->save();
    }
    $hr = expViewer($this->x, 'hr');
    $file = expDownload($hr, expRun($hr, 'leave_requests', []));
    expFormulaAssertNeutralised($file, EXP_FORMULA_PAYLOADS);

    $types = [];
    foreach (array_slice(expCells($file), 1) as $row) {
        foreach ($row as $cell) {
            $types[$cell::class] = true;
        }
    }
    expect(isset($types[NumericCell::class]))->toBeTrue('EXP: numbers (amount) are not typed numeric cells')
        ->and(isset($types[DateTimeCell::class]))->toBeTrue('EXP: dates (starts_on) are not typed date cells');
});

it('EXP: (4) contract notes that look like formulas are literal text', function () {
    $w = $this->x->w;
    foreach (EXP_FORMULA_PAYLOADS as $i => $p) {
        Contract::factory()->create([
            'employee_id' => $w->colleague->employee_id, 'starts_on' => '2020-0'.($i + 1).'-01', 'ends_on' => '2020-0'.($i + 1).'-28', 'notes' => $p,
        ]);
    }
    $hr = expViewer($this->x, 'hr');
    expFormulaAssertNeutralised(expDownload($hr, expRun($hr, 'contracts', ['employee_id' => $w->colleague->employee_id])), EXP_FORMULA_PAYLOADS);
});
