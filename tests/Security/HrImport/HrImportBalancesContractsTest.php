<?php

declare(strict_types=1);

/*
 * SECURITY SPEC: HR go-live imports of OPENING LEAVE BALANCES and CURRENT CONTRACTS (owner request, 2026-11-24; FULL
 * tier, security review). Specs first. Contract picks: HrImportSupport.php.
 * Opening balances (as of `as_of`; entitled + carried over), the single endpoint's rules (RecordOpeningBalance, D9):
 *  - happy: an opening entry dated as_of; the ledger rows the import adds for that employee, type and year total
 *    entitled + carried over;
 *  - as_of is required (422 at upload); an unknown employee number, a leave type without a balance (balance_mode
 *    none), as_of before the hire date, or the same type twice for one employee in the file → row error;
 *  - (d) an existing opening balance for that type and year → needs_choice; confirm without a choice → 422, nothing
 *    written; skip → no new ledger row (no silent second opening);
 *  - (b) one invalid row → nothing written.
 * Contracts:
 *  - happy: the contract is created with its type, dates and salary;
 *  - an unknown employee, an unknown type, or an end before the start → row error;
 *  - (d) a contract overlapping an existing one → needs_choice; confirm without a choice → 422; skip → nothing added;
 *  - (b) one invalid row → nothing written.
 * Tagged: fails today (no hr-imports routes).
 */

use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Contract;

require_once __DIR__.'/HrImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->x = hiWorld();
    // Hire dates the rules below rely on.
    $this->x->w->employee->employee->forceFill(['hire_date' => '2024-01-01'])->save();
    $this->x->w->colleague->employee->forceFill(['hire_date' => '2026-11-26'])->save();
});

function hiLedger(string $employeeId, string $typeId, int $year): array
{
    return DB::table('leave_balance_entries')->where('employee_id', $employeeId)->where('leave_type_id', $typeId)->where('year', $year)->get()->all();
}

describe('opening balances', function () {
    it('HR-IMPORT balances (happy): an opening entry dated as_of, totalling entitled + carried over', function () {
        $x = $this->x;
        $emp = $x->w->employee->fresh()->employee;
        $id = hiImport($x->w->hr, 'opening-balances', hiXlsx('opening-balances', [hiBal((string) $emp->employee_number, 'سنوية استيراد', 12, 3)]), ['as_of' => '2026-11-30']);
        expect(hiRowStatus($x->w->hr, $id, 2))->toBe('ok');
        expect(hiConfirm($x->w->hr, $id)->status())->toBe(200);
        $rows = hiLedger($emp->id, $x->annual->id, 2026);
        $opening = array_values(array_filter($rows, fn ($r) => $r->kind === 'opening'));
        expect($opening)->toHaveCount(1, 'HR-IMPORT balances: not exactly one opening entry')
            ->and((string) $opening[0]->effective_on)->toStartWith('2026-11-30')
            ->and(round(array_sum(array_map(fn ($r) => (float) $r->amount, $rows)), 2))->toBe(15.0, 'HR-IMPORT balances: the entries do not total entitled + carried over');
    });

    it('HR-IMPORT balances: as_of is required', function () {
        $x = $this->x;
        $r = hiUpload($x->w->hr, 'opening-balances', hiXlsx('opening-balances', [hiBal(hiNumber($x->w->employee), 'سنوية استيراد', 5)]));
        expect($r->status())->toBe(422, 'HR-IMPORT balances: an upload without as_of answered '.$r->status())
            ->and($r->json('errors.as_of'))->not->toBeNull();
    });

    it('HR-IMPORT balances (f/b): unknown employee, a type without a balance, before the hire date, a type twice → row errors; nothing written', function () {
        $x = $this->x;
        $n = hiNumber($x->w->employee);
        $id = hiImport($x->w->hr, 'opening-balances', hiXlsx('opening-balances', [
            hiBal('NO-SUCH-NUMBER', 'سنوية استيراد', 5),          // row 2
            hiBal($n, 'بلا رصيد استيراد', 5),                      // row 3: balance_mode none
            hiBal(hiNumber($x->w->colleague), 'سنوية استيراد', 5), // row 4: as_of before the hire date
            hiBal($n, 'سنوية استيراد', 5),                        // rows 5 and 6: the same type twice
            hiBal($n, 'سنوية استيراد', 7),
        ]), ['as_of' => '2026-11-25']);
        foreach ([2, 3, 4] as $row) {
            expect(hiRowStatus($x->w->hr, $id, $row))->toBe('error', "HR-IMPORT balances: row {$row} is not an error");
        }
        expect([hiRowStatus($x->w->hr, $id, 5), hiRowStatus($x->w->hr, $id, 6)])->toContain('error');
        $before = hiFootprint();
        expect(hiConfirm($x->w->hr, $id)->status())->toBe(422)->and(hiFootprint())->toBe($before);
    });

    it('HR-IMPORT balances (d): an existing opening for the type and year needs a choice; no choice → 422; skip adds nothing', function () {
        $x = $this->x;
        $emp = $x->w->employee->fresh()->employee;
        $file = hiXlsx('opening-balances', [hiBal((string) $emp->employee_number, 'سنوية استيراد', 9)]);
        $first = hiImport($x->w->hr, 'opening-balances', $file, ['as_of' => '2026-11-30']);
        expect(hiConfirm($x->w->hr, $first)->status())->toBe(200, 'setup: the first opening was not applied');
        $ledger = count(hiLedger($emp->id, $x->annual->id, 2026));

        $id = hiImport($x->w->hr, 'opening-balances', $file, ['as_of' => '2026-11-30']);
        expect(hiRowStatus($x->w->hr, $id, 2))->toBe('needs_choice', 'HR-IMPORT balances (d): a second opening is not a conflict');
        expect(hiConfirm($x->w->hr, $id)->status())->toBe(422)
            ->and(count(hiLedger($emp->id, $x->annual->id, 2026)))->toBe($ledger);
        expect(hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'skip']])->status())->toBe(200)
            ->and(hiConfirm($x->w->hr, $id)->status())->toBe(200)
            ->and(count(hiLedger($emp->id, $x->annual->id, 2026)))->toBe($ledger, 'HR-IMPORT balances (d): a second opening was written');
    });
});

describe('contracts', function () {
    it('HR-IMPORT contracts (happy): the contract is created with its type, dates and salary', function () {
        $x = $this->x;
        $emp = $x->w->employee->fresh()->employee;
        $id = hiImport($x->w->hr, 'contracts', hiXlsx('contracts', [hiCon((string) $emp->employee_number, '2027-01-01', '2027-12-31', 4500, 'fixed_term', 'عقد مستورد')]));
        expect(hiRowStatus($x->w->hr, $id, 2))->toBe('ok');
        expect(hiConfirm($x->w->hr, $id)->status())->toBe(200);
        $c = Contract::query()->where('employee_id', $emp->id)->where('starts_on', '2027-01-01')->first();
        expect($c)->not->toBeNull('HR-IMPORT contracts: no contract created')
            ->and($c->type->value)->toBe('fixed_term')
            ->and($c->ends_on->toDateString())->toBe('2027-12-31')
            ->and((float) $c->salary)->toBe(4500.0)
            ->and($c->created_by_user_id)->toBe($x->w->hr->id);
    });

    it('HR-IMPORT contracts (f/b): unknown employee, unknown type, end before start → row errors; nothing written', function () {
        $x = $this->x;
        $n = hiNumber($x->w->employee);
        $id = hiImport($x->w->hr, 'contracts', hiXlsx('contracts', [
            hiCon($n, '2027-01-01', '2027-06-30', 3000),            // row 2: valid
            hiCon('NO-SUCH-NUMBER', '2027-01-01', '2027-06-30', 3000), // row 3
            hiCon($n, '2028-01-01', '2028-06-30', 3000, 'lifetime'),  // row 4
            hiCon($n, '2029-06-30', '2029-01-01', 3000),             // row 5
        ]));
        foreach ([3, 4, 5] as $row) {
            expect(hiRowStatus($x->w->hr, $id, $row))->toBe('error', "HR-IMPORT contracts: row {$row} is not an error");
        }
        $before = hiFootprint();
        expect(hiConfirm($x->w->hr, $id)->status())->toBe(422)->and(hiFootprint())->toBe($before);
    });

    it('HR-IMPORT contracts (d): a contract overlapping an existing one needs a choice; no choice → 422; skip adds nothing', function () {
        $x = $this->x;
        $emp = $x->w->employee->fresh()->employee;
        Contract::factory()->create(['employee_id' => $emp->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $id = hiImport($x->w->hr, 'contracts', hiXlsx('contracts', [hiCon((string) $emp->employee_number, '2026-06-01', '2027-05-31', 5000)]));
        expect(hiRowStatus($x->w->hr, $id, 2))->toBe('needs_choice', 'HR-IMPORT contracts (d): an overlapping contract is not a conflict');
        $before = hiFootprint();
        expect(hiConfirm($x->w->hr, $id)->status())->toBe(422)->and(hiFootprint())->toBe($before);
        expect(hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'skip']])->status())->toBe(200)
            ->and(hiConfirm($x->w->hr, $id)->status())->toBe(200)
            ->and(hiFootprint())->toBe($before, 'HR-IMPORT contracts (d): skip added a contract');
    });
});
