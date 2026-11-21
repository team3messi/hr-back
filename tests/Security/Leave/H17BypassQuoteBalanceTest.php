<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of H-17 / P-B10). Target area: tests/Security/Leave/.
 * Scenario: the fix drops restricted types from team/employee balances (ListEmployeeBalances.php:36) and 404s the
 * restricted balance history (BalanceController.php:216-218). But POST /leave-requests/quote with
 * employee_id=<subordinate> and leave_type_id=<sick> is allowed to the manager (LeaveSpecRequest.php:25-43, on behalf
 * of a subordinate) and QuoteController.php:56-63 returns `balances[].before` = the subordinate's remaining sick
 * balance, i.e. how many sick days they took this year (here 2).
 * Safe: the manager's quote for a restricted type is refused (403/422) or carries no balance (balances null).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
    $this->sick = lvType('sick');
    expect($this->sick->attachment_restricted)->toBeTrue();
});

it('H-17 bypass: a manager\'s quote never reveals a subordinate\'s restricted (sick) balance', function () {
    lvRequest($this->team['employee'], $this->sick, ['2026-11-10', '2026-11-11']);
    Sanctum::actingAs($this->team['managerUser']);

    $r = $this->postJson('/api/v1/leave-requests/quote', [
        'employee_id' => $this->team['employee']->id, 'leave_type_id' => $this->sick->id,
        'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22',
    ]);

    expect($r->status() !== 200 || $r->json('data.balances') === null)
        ->toBeTrue('H-17 bypass: the quote shows the subordinate\'s sick balance: '.json_encode($r->json('data.balances')));
});
