<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner row RN-1, triage file; extends M-6 / F6; security review, 2026-11-23). Target: tests/Security/Employees/.
 * Written from the owner's row only (not from the implementation):
 * GET contract-renewals/{id}: an HR preparer (contracts.renewals.manage) WITH employees.view_financial also receives
 * `current_salary` on the case DETAIL, like proposed_salary.
 * Kept (pinned here): never to the case's own subject (an HR member never sees its own case); never in lists or for
 * other viewers (managers, the CEO / Deputy outside the M-6 decider rule, the system admin); EVERY HR view is audited
 * like the decider's (`salary_viewed`, no value); the system admin's audit view never holds the value; salary figures in
 * notes stay refused (covered by F6M6DeciderSalaryTest).
 * DECIDED (2026-11-23, owner "like proposed_salary"): current_salary is present on the case for HR EXACTLY when
 * proposed_salary is (same statuses, same viewers, never one's own case): asserted as an equivalence.
 * Tagged: fails today (HR gets no current_salary on the case).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

require_once dirname(__DIR__, 2).'/Feature/Requests/needs_helpers.php';

function rn1As(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

function rn1Show(User $u, string $url): array
{
    rn1As($u);
    $r = test()->getJson($url);

    return [$r->status(), (array) $r->json('data'), (string) $r->getContent()];
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 06:00:00');
    $this->w = needsWorld(); // hr, admin (hr), deputy, manager (head of IT), employee (IT)
    $this->ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $this->w->ops);
    $this->sa = tap(User::factory()->create())->assignRole(Role::SystemAdmin->value);
    rn1As($this->w->admin);
    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts", [
        'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '1500000.00',
    ])->assertCreated();
    rn1As($this->w->admin); // an HR member's own case: its contract is created by the other HR member
    $this->postJson("/api/v1/employees/{$this->w->hr->employee_id}/contracts", [
        'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '2700000.00',
    ])->assertCreated();
    app(ProcessContractRenewals::class)->handle();
    $this->case = ContractRenewalCase::query()->where('employee_id', $this->w->employee->employee_id)->firstOrFail();
    $this->ownCase = ContractRenewalCase::query()->where('employee_id', $this->w->hr->employee_id)->firstOrFail();
    $this->url = "/api/v1/contract-renewals/{$this->case->id}";
});

it('RN-1 (decided: "like proposed_salary"): HR gets current_salary on the case EXACTLY when it gets proposed_salary; each reveal audited without the value', function () {
    $fail = [];
    $seen = 0;
    $step = function (string $state) use (&$fail, &$seen): void {
        foreach (['hr' => $this->w->hr, 'second HR' => $this->w->admin] as $who => $viewer) {
            $before = DB::table('audit_logs')->pluck('id')->all();
            [$status, $data] = rn1Show($viewer, $this->url);
            if ($status !== 200) {
                $fail[] = "{$who} ({$state}): the case answered {$status}";

                continue;
            }
            $current = array_key_exists('current_salary', $data);
            if ($current !== array_key_exists('proposed_salary', $data)) {
                $fail[] = "{$who} ({$state}): current_salary ".($current ? 'present' : 'absent').', proposed_salary '.($current ? 'absent' : 'present');
            }
            if (! $current) {
                continue;
            }
            $seen++;
            if (($data['current_salary'] ?? null) !== '1500000.00') {
                $fail[] = "{$who} ({$state}): current_salary = ".json_encode($data['current_salary']);
            }
            $rows = DB::table('audit_logs')->whereNotIn('id', $before)->where('actor_user_id', $viewer->id)->where('action', 'salary_viewed')->get()
                ->filter(fn ($r): bool => $r->subject_id === $this->case->id || str_contains((string) $r->meta, $this->case->id));
            if ($rows->isEmpty()) {
                $fail[] = "{$who} ({$state}): the reveal is not audited as salary_viewed";
            } elseif (str_contains((string) json_encode($rows->all()), '1500000')) {
                $fail[] = "{$who} ({$state}): the salary_viewed row holds the value";
            }
        }
    };
    $step('awaiting recommendation');
    rn1As($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'notes' => 'Good year', 'proposed_salary' => '1650000.00'])->assertOk();
    $step('awaiting decision');
    rn1As($this->w->deputy);
    $this->postJson($this->url.'/decide', ['decision' => 'renew'])->assertOk();
    $step('decided');
    if ($seen === 0) {
        $fail[] = 'HR never receives current_salary (proposed_salary is visible to HR while the case awaits the decision, M-6)';
    }
    expect($fail)->toBe([], "RN-1:\n".implode("\n", $fail));
});

it('RN-1: a renewals preparer WITHOUT employees.view_financial gets no current_salary', function () {
    $preparer = moveUserToDepartment(userWithRoleList(Role::Employee), $this->w->ops);
    $preparer->givePermissionTo(['contracts.renewals.manage', 'contracts.view_all']);
    [$status, $data, $body] = rn1Show($preparer, $this->url);
    expect($status === 200 ? array_key_exists('current_salary', $data) || str_contains($body, '1500000') : false)
        ->toBeFalse('RN-1: a preparer without view_financial reads the salary');
    // the rule is reachable: HR (with view_financial) does get it
    expect(rn1Show($this->w->hr, $this->url)[1]['current_salary'] ?? null)->toBe('1500000.00');
});

it('RN-1: never in the renewals list, never to managers, the CEO, the system admin, and never on an HR member\'s own case', function () {
    expect(rn1Show($this->w->hr, $this->url)[1]['current_salary'] ?? null)->toBe('1500000.00', 'setup: RN-1 not built');
    rn1As($this->w->hr);
    expect(str_contains((string) $this->getJson('/api/v1/contract-renewals?per_page=100')->getContent(), '1500000'))->toBeFalse('RN-1: the salary is in the renewals list');
    foreach (['manager' => $this->w->manager, 'ceo' => $this->ceo, 'system admin' => $this->sa, 'deputy (not yet deciding)' => $this->w->deputy] as $who => $viewer) {
        [, $data, $body] = rn1Show($viewer, $this->url);
        expect(array_key_exists('current_salary', $data) || str_contains($body, '1500000'))->toBeFalse("RN-1: {$who} reads the salary on the case");
    }
    [$status, $data, $body] = rn1Show($this->w->hr, "/api/v1/contract-renewals/{$this->ownCase->id}");
    expect($status !== 200 || (! array_key_exists('current_salary', $data) && ! str_contains($body, '2700000')))
        ->toBeTrue('RN-1: an HR member reads the salary on its own renewal case');
});

it('RN-1: the system admin\'s audit view never holds the salary value', function () {
    expect(rn1Show($this->w->hr, $this->url)[1]['current_salary'] ?? null)->toBe('1500000.00', 'setup: RN-1 not built');
    rn1As($this->sa);
    $body = (string) $this->getJson("/api/v1/audit-logs?per_page=100&subject_id={$this->case->id}")->assertOk()->getContent();
    expect(str_contains($body, '1500000'))->toBeFalse('RN-1: the system admin reads the salary in the audit log');
});
