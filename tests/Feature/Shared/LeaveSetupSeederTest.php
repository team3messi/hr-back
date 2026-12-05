<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Employees\Models\Employee;

it('seeds the 5 system leave types with the agreed rules', function () {
    $this->seed(LeaveSetupSeeder::class);

    $types = DB::table('leave_types')->pluck('balance_mode', 'code')->all();

    expect($types)->toEqualCanonicalizing([
        'annual' => 'accrual_monthly', 'sick' => 'annual_grant', 'unpaid' => 'none',
        'maternity' => 'none', 'hourly' => 'monthly_quota',
    ])
        ->and(DB::table('leave_types')->where('code', 'maternity')->value('fixed_per_request'))->toEqual('98.00')
        ->and(DB::table('leave_types')->where('code', 'annual')->value('carry_over_max'))->toEqual('366.00')
        ->and((bool) DB::table('leave_types')->where('code', 'sick')->value('attachment_restricted'))->toBeTrue();
});

it('seeds the D8 entitlements per employment type', function () {
    $this->seed(LeaveSetupSeeder::class);

    $amount = fn (string $code, string $type) => DB::table('leave_entitlement_defaults')
        ->join('leave_types', 'leave_types.id', '=', 'leave_entitlement_defaults.leave_type_id')
        ->where(['leave_types.code' => $code, 'employment_type' => $type])->value('amount');

    expect($amount('annual', 'permanent'))->toEqual('24.00') // V53: 2 days a month
        ->and($amount('annual', 'trainee'))->toBeNull()
        ->and($amount('sick', 'trainee'))->toEqual('7.00')
        ->and($amount('hourly', 'permanent'))->toEqual('180.00');
});

it('seeds the default approval chains: leave = manager -> HR, administrative need = manager -> Administration', function () {
    $this->seed(LeaveSetupSeeder::class);

    $steps = fn (string $type) => DB::table('approval_chain_steps')
        ->join('approval_chains', 'approval_chains.id', '=', 'approval_chain_steps.approval_chain_id')
        ->where('request_type', $type)->orderBy('position')
        ->get(['approver_kind', 'approver_role'])->map(fn ($s) => $s->approver_role ?? $s->approver_kind)->all();

    expect($steps('leave'))->toBe(['department_manager', 'hr'])
        ->and($steps('administrative_need'))->toBe(['department_manager', 'hr'])
        ->and($steps('fingerprint_correction'))->toBe(['department_manager', 'hr']);
});

it('is idempotent and never overwrites HR changes', function () {
    $this->seed(LeaveSetupSeeder::class);
    DB::table('leave_types')->where('code', 'annual')->update(['carry_over_max' => 5]);

    $this->seed(LeaveSetupSeeder::class);

    expect(DB::table('leave_types')->count())->toBe(5)
        ->and(DB::table('approval_chains')->count())->toBe(5)
        ->and(DB::table('leave_types')->where('code', 'annual')->value('carry_over_max'))->toEqual('5.00');
});

it('protects the append-only ledger at database level', function () {
    $this->seed(LeaveSetupSeeder::class);
    $employee = Employee::factory()->create();
    $id = (string) Str::uuid7();

    DB::table('leave_balance_entries')->insert([
        'id' => $id, 'employee_id' => $employee->id, 'year' => 2026, 'kind' => 'opening', 'amount' => 10,
        'effective_on' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
        'leave_type_id' => DB::table('leave_types')->where('code', 'annual')->value('id'),
    ]);

    // Each attempt runs in its own savepoint, so the first failure doesn't abort the test transaction.
    expect(fn () => DB::transaction(fn () => DB::table('leave_balance_entries')->where('id', $id)->update(['amount' => 99])))
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::transaction(fn () => DB::table('leave_balance_entries')->where('id', $id)->delete()))
        ->toThrow(QueryException::class, 'append-only');
});

it('has the append-only trigger on the approval timeline', function () {
    $triggers = DB::table('pg_trigger')->where('tgname', 'approval_events_no_update_delete')->count();

    expect($triggers)->toBe(1);
});

it('makes leave eligibility explicit per employment type (interns: sick, hourly, unpaid only)', function () {
    $this->seed(LeaveSetupSeeder::class);

    $eligible = fn (string $type) => DB::table('leave_entitlement_defaults')
        ->join('leave_types', 'leave_types.id', '=', 'leave_entitlement_defaults.leave_type_id')
        ->where(['employment_type' => $type, 'is_eligible' => true])->orderBy('code')->pluck('code')->all();

    expect($eligible('trainee'))->toBe(['hourly', 'sick', 'unpaid'])
        ->and($eligible('permanent'))->toBe(['annual', 'hourly', 'maternity', 'sick', 'unpaid'])
        ->and(DB::table('leave_entitlement_defaults')->count())->toBe(20);
});
