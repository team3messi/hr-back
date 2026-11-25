<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision W-10, docs/DECISIONS.md; F6, H-04; security review, 2026-11-23).
 * Target: tests/Security/Frontend/. Written from the triage answer only (not from the implementation):
 * POST /api/v1/employees accepts an optional `contract` block with the SAME validation and rights as
 * POST employees/{id}/contracts (salary rules included), in ONE transaction: no half-created employee.
 * Method: rights are checked by EQUIVALENCE (no rule re-typed here): for the same actor and contract body, the
 * standalone POST employees/{existing}/contracts decides; the combined call must succeed exactly when it does, and
 * when it is refused (403/422) no employee is created. Validation errors of the block are 422 under `contract.*`.
 * Tagged: fails today (the block is ignored: the employee is created without a contract).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function employeeWithContractActingAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

function employeeWithContractPayload(stdClass|CoreWorld $w, string $n, ?array $contract): array
{
    return array_filter([
        'employee_number' => "W10-{$n}", 'full_name_ar' => "موظف {$n}", 'full_name_en' => "Hire {$n}", 'gender' => 'male',
        'email' => "w10-{$n}@example.test", 'department_id' => $w->it->id, 'job_title_id' => JobTitle::factory()->create()->id,
        'hire_date' => '2026-11-01', 'employment_type' => 'fixed_term', 'contract' => $contract,
    ], fn ($v) => $v !== null);
}

function employeeContractFields(array $override = []): array
{
    return [...['type' => 'fixed_term', 'starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'salary' => '1500000.00'], ...$override];
}

function employeeWithContractCreated(string $n): bool
{
    return DB::table('employees')->where('employee_number', "W10-{$n}")->exists();
}

function postEmployeeWithContract(User $actor, array $payload): TestResponse
{
    employeeWithContractActingAs($actor);
    DB::beginTransaction();
    try {
        return test()->postJson('/api/v1/employees', $payload);
    } finally {
        DB::commit();
    }
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
});

it('W-10: HR creates an employee with its contract in one call (contract stored with its salary)', function () {
    $r = postEmployeeWithContract($this->w->hr, employeeWithContractPayload($this->w, 'ok', employeeContractFields()));
    expect($r->status())->toBe(201, 'W-10: answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));
    $employee = DB::table('employees')->where('employee_number', 'W10-ok')->value('id');
    $contract = DB::table('contracts')->where('employee_id', $employee)->first();
    expect($contract)->not->toBeNull('W-10: the contract block was ignored (no contract row)')
        ->and((string) $contract->salary)->toBe('1500000.00');
});

it('W-10: an invalid contract block is a 422 under contract.* and NO employee is created', function () {
    $bad = [
        'negative salary' => ['salary' => '-1'], 'three decimals' => ['salary' => '10.555'], 'too large' => ['salary' => '99999999999'],
        'ends before start' => ['ends_on' => '2026-10-01'], 'unknown type' => ['type' => 'intern'], 'no start' => ['starts_on' => null],
    ];
    $fail = [];
    foreach ($bad as $what => $override) {
        $n = str_replace(' ', '-', $what);
        $r = postEmployeeWithContract($this->w->hr, employeeWithContractPayload($this->w, $n, array_filter(employeeContractFields($override), fn ($v) => $v !== null)));
        $keys = array_keys((array) $r->json('errors'));
        if ($r->status() !== 422 || ! collect($keys)->contains(fn (string $k): bool => str_starts_with($k, 'contract.'))) {
            $fail[] = "{$what}: {$r->status()} errors[".implode(',', $keys).']';
        }
        if (employeeWithContractCreated($n)) {
            $fail[] = "{$what}: a half-created employee exists";
        }
    }
    expect($fail)->toBe([], "W-10:\n".implode("\n", $fail));
});

it('W-10 (rights by equivalence): the block succeeds exactly when POST employees/{id}/contracts would; a refusal creates nothing', function () {
    $existing = $this->w->colleague->employee;
    $managerOnly = CoreWorld::user($this->w->ops);
    $managerOnly->givePermissionTo(['employees.manage', 'employees.view_all']);            // may hire, no contract right
    $noFinancial = CoreWorld::user($this->w->ops);
    $noFinancial->givePermissionTo(['employees.manage', 'employees.view_all', 'contracts.manage', 'contracts.view_all']); // no view_financial
    $fail = [];
    foreach (['HR' => $this->w->hr, 'employees.manage only' => $managerOnly, 'no view_financial' => $noFinancial] as $who => $actor) {
        foreach (['with salary' => employeeContractFields(), 'without salary' => employeeContractFields(['salary' => null])] as $variant => $contract) {
            $contract = array_filter($contract, fn ($v) => $v !== null);
            employeeWithContractActingAs($actor);
            DB::beginTransaction();
            try {
                $standalone = $this->postJson("/api/v1/employees/{$existing->id}/contracts", $contract)->status();
            } finally {
                DB::rollBack();
            }
            $n = substr(md5($who.$variant), 0, 8);
            $combined = postEmployeeWithContract($actor, employeeWithContractPayload($this->w, $n, $contract))->status();
            $okStandalone = $standalone >= 200 && $standalone < 300;
            if ($okStandalone !== ($combined === 201)) {
                $fail[] = "{$who} / {$variant}: standalone {$standalone}, combined {$combined}";
            }
            if ($combined !== 201 && employeeWithContractCreated($n)) {
                $fail[] = "{$who} / {$variant}: refused ({$combined}) but the employee was created";
            }
        }
    }
    expect($fail)->toBe([], "W-10:\n".implode("\n", $fail));
    expect(postEmployeeWithContract($managerOnly, employeeWithContractPayload($this->w, 'plain', null))->status())->toBe(201, 'setup: the employees.manage-only actor cannot hire at all');
});

it('W-10 bypass: a block that fails inside CreateContract (fixed term without an end) rolls back the employee AND sends nothing', function () {
    Notification::fake();
    Mail::fake();
    $jobs = DB::table('jobs')->count();
    $r = postEmployeeWithContract($this->w->hr, employeeWithContractPayload($this->w, 'late', ['type' => 'fixed_term', 'starts_on' => '2026-11-01', 'salary' => '1000.00']));
    expect($r->status())->toBe(422, 'W-10: answered '.$r->status())
        ->and(collect(array_keys((array) $r->json('errors')))->contains(fn (string $k): bool => str_starts_with($k, 'contract.')))->toBeTrue('W-10: the late refusal is not under contract.*')
        ->and(employeeWithContractCreated('late'))->toBeFalse('W-10: a half-created employee exists')
        ->and(DB::table('users')->where('email', 'w10-late@example.test')->exists())->toBeFalse('W-10: the account survived the rollback');
    Notification::assertNothingSent();
    Mail::assertNothingOutgoing();
    expect(DB::table('jobs')->count())->toBe($jobs, 'W-10: a job was queued for an employee that does not exist');
});
