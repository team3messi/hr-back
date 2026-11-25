<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (F6 + owner decision M-6, the decisions "Owner decisions on the security review's review").
 * Narrow exception to F6: the decider of an OPEN renewal or termination case sees THAT ONE employee's current salary ON
 * THE CASE ONLY, while the case awaits THEIR decision. Never in lists, exports or other screens; every such view is
 * audited; HR must not put salary figures in free-text notes (the recommendation / note fields reject them).
 * CONTRACT fixed here (contract silent): the case resource carries `current_salary` (string decimal) for that decider
 * while the case awaits their decision, and the key is ABSENT otherwise; each such GET writes one audit_logs row by the
 * decider naming the case (subject_id = case id, or the case id in meta); salary detection in free text = the
 * employee's actual current salary amount appearing in the text, as plain digits, with "," / "." / " " / Arabic "٬"
 * thousands separators, or in Arabic-Indic digits → 422 on that field.
 * AMBIGUITY (reported): termination requests have no show route (list rows only, M-2), so the salary for a pending
 * protected-account termination is spec'd on the decider's LIST ROW for that request only.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

require_once dirname(__DIR__, 2).'/Feature/Requests/needs_helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 06:00:00');
    $this->w = needsWorld(); // hr, admin (hr), deputy, manager (head of IT), employee (IT)
    $this->ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $this->w->ops);
    Sanctum::actingAs($this->w->admin);
    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts", [
        'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '1500000.00',
    ])->assertCreated();
    app(ProcessContractRenewals::class)->handle();
    $this->case = ContractRenewalCase::query()->firstOrFail();
    $this->url = "/api/v1/contract-renewals/{$this->case->id}";
    app('auth')->forgetGuards();
});

function m6Recommend($test, string $notes = 'Good year'): void
{
    Sanctum::actingAs($test->w->hr);
    $test->postJson($test->url.'/recommend', ['recommendation' => 'renew', 'notes' => $notes])->assertOk();
}

it('M-6: the Deputy sees the salary on the case while it awaits their decision (audited), and nowhere else', function () {
    m6Recommend($this);
    Sanctum::actingAs($this->w->deputy);
    $before = DB::table('audit_logs')->pluck('id')->all();

    expect($this->getJson($this->url)->assertOk()->json('data.current_salary'))->toBe('1500000.00', 'M-6: the decider can\'t see the salary on the case');
    $rows = DB::table('audit_logs')->whereNotIn('id', $before)->where('actor_user_id', $this->w->deputy->id)->where('action', 'salary_viewed')->get()
        ->filter(fn ($r): bool => $r->subject_id === $this->case->id || str_contains((string) $r->meta, $this->case->id));
    expect($rows)->not->toBeEmpty('M-6: the decider\'s view of the salary was not audited as salary_viewed');
    expect(str_contains((string) json_encode($rows->all()), '1500000'))->toBeFalse('M-6: the salary_viewed audit row holds the salary value');

    foreach (['/api/v1/contract-renewals', "/api/v1/employees/{$this->w->employee->employee_id}", "/api/v1/employees/{$this->w->employee->employee_id}/contracts"] as $other) {
        $r = $this->getJson($other);
        expect(str_contains($r->getContent(), '1500000'))->toBeFalse("M-6: the Deputy reads the salary on {$other}");
    }
});

it('M-6 guard: the salary is absent on the case before it awaits the decision, after the decision, and for non-deciders', function () {
    Sanctum::actingAs($this->w->deputy);
    expect(array_key_exists('current_salary', (array) $this->getJson($this->url)->assertOk()->json('data')))->toBeFalse('M-6: salary shown before the case awaits the decision');

    m6Recommend($this);
    Sanctum::actingAs($this->w->deputy);
    $this->postJson($this->url.'/decide', ['decision' => 'renew'])->assertOk();
    expect(array_key_exists('current_salary', (array) $this->getJson($this->url)->assertOk()->json('data')))->toBeFalse('M-6: salary still shown after the decision');

    foreach (['ceo' => $this->ceo, 'manager' => $this->w->manager] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        $r = $this->getJson($this->url);
        expect(str_contains($r->getContent(), '1500000'))->toBeFalse("M-6: {$who} reads the salary on the case");
    }
});

it('M-6: HR cannot put the employee\'s salary figure in a recommendation note; the decider cannot put it in a decision note', function (string $figure) {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'notes' => "Renew at {$figure} per month"])
        ->assertUnprocessable()->assertJsonValidationErrors('notes');

    m6Recommend($this);
    Sanctum::actingAs($this->w->deputy);
    $this->postJson($this->url.'/decide', ['decision' => 'renew', 'note' => "Keep {$figure}"])
        ->assertUnprocessable()->assertJsonValidationErrors('note');
})->with(['1500000', '1,500,000', '1.500.000', '1 500 000', '1٬500٬000', '١٥٠٠٠٠٠', '1500000.00']);

it('M-6 guard: ordinary notes are accepted', function () {
    m6Recommend($this, 'Strong performance, recommend renewal for one year');
    Sanctum::actingAs($this->w->deputy);
    $this->postJson($this->url.'/decide', ['decision' => 'renew', 'note' => 'Approved for 12 months'])->assertOk();
});

it('M-6: a pending protected-account termination shows that employee\'s salary to its decider only, on that request\'s row', function () {
    // HR (admin) has a salary contract (created by hr); hr submits admin's termination → a pending V19 request.
    Sanctum::actingAs($this->w->hr);
    $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/contracts", ['type' => 'permanent', 'starts_on' => '2026-01-01', 'salary' => '2200000.00'])->assertCreated();
    $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/terminate", ['terminated_at' => '2026-12-01', 'termination_reason' => 'Restructuring'])->assertStatus(202);

    Sanctum::actingAs($this->ceo); // a decider (CEO or Deputy)
    $rows = collect($this->getJson('/api/v1/termination-requests')->assertOk()->json('data'));
    expect($rows->first()['current_salary'] ?? null)->toBe('2200000.00', 'M-6: the termination decider can\'t see the salary on the request');

    Sanctum::actingAs($this->w->hr); // the requester, not the decider
    expect(str_contains($this->getJson('/api/v1/termination-requests')->getContent(), '2200000'))->toBeFalse('M-6: a non-decider reads the salary on the request');
});

/*
 * Owner decision (2026-11-22): the renewal recommendation carries a structured `proposed_salary` (IQD, string decimal
 * like salary), set by HR in POST contract-renewals/{id}/recommend, protected like salary: visible ONLY to HR and to the
 * case's decider while the case awaits their decision (the M-6 rule); ABSENT in lists, exports and for everyone else;
 * "[hidden]" in audit values for the system admin.
 */
it('M-6 proposed_salary: HR sets it; HR and the waiting decider see it on the case; absent in lists and for others', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'notes' => 'Good year', 'proposed_salary' => '1650000.00'])->assertOk();

    expect($this->getJson($this->url)->assertOk()->json('data.proposed_salary'))->toBe('1650000.00', 'M-6: HR can\'t read the proposed salary');
    Sanctum::actingAs($this->w->deputy);
    expect($this->getJson($this->url)->assertOk()->json('data.proposed_salary'))->toBe('1650000.00', 'M-6: the waiting decider can\'t read the proposed salary');

    foreach (['hr' => $this->w->hr, 'deputy' => $this->w->deputy, 'ceo' => $this->ceo, 'manager' => $this->w->manager] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        $list = $this->getJson('/api/v1/contract-renewals');
        expect(str_contains($list->getContent(), '1650000'))->toBeFalse("M-6: the proposed salary is in the renewals list for {$who}");
    }
    foreach (['ceo' => $this->ceo, 'manager' => $this->w->manager] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        expect(str_contains($this->getJson($this->url)->getContent(), '1650000'))->toBeFalse("M-6: {$who} reads the proposed salary");
    }

    Sanctum::actingAs($this->w->deputy);
    $this->postJson($this->url.'/decide', ['decision' => 'renew'])->assertOk();
    expect(array_key_exists('proposed_salary', (array) $this->getJson($this->url)->assertOk()->json('data')))->toBeFalse('M-6: the decider still reads the proposed salary after deciding');
});

it('M-6 proposed_salary: values are "[hidden]" for the system admin in the audit log, visible to HR', function () {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'notes' => 'Good year', 'proposed_salary' => '1650000.00'])->assertOk();

    $sa = tap(User::factory()->create())->assignRole(Role::SystemAdmin->value);
    Sanctum::actingAs($sa);
    $rows = collect($this->getJson("/api/v1/audit-logs?subject_id={$this->case->id}")->assertOk()->json('data'));
    expect($rows)->not->toBeEmpty()
        ->and(str_contains((string) json_encode($rows->all()), '1650000'))->toBeFalse('M-6: the system admin reads the proposed salary')
        ->and($rows->contains(fn (array $r): bool => ($r['new_values']['proposed_salary'] ?? null) === '[hidden]'))->toBeTrue('M-6: no "[hidden]" proposed_salary for the system admin');

    Sanctum::actingAs($this->w->hr);
    expect(str_contains((string) json_encode($this->getJson("/api/v1/audit-logs?subject_id={$this->case->id}")->json('data')), '1650000'))->toBeTrue();
});

it('M-6 proposed_salary: an invalid amount is refused (422)', function (string $amount) {
    Sanctum::actingAs($this->w->hr);
    $this->postJson($this->url.'/recommend', ['recommendation' => 'renew', 'proposed_salary' => $amount])
        ->assertUnprocessable()->assertJsonValidationErrors('proposed_salary');
})->with(['-1', 'abc', '1.234', '99999999999.00']);
