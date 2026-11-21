<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). P-B15 + H-21 (owner: "Yes, as recommended": future days only; the past needs a second
 * person). Scenario: an HR member (leave.record_any_date) shortens an employee's completed 3-day leave of last week to
 * its first day: POST /leave-requests/{id}/shorten {ends_on: first day} → 200, 2 days already TAKEN are refunded to the
 * balance, with nobody else involved. Safe (owner H-21+: "stays IMPOSSIBLE (no second-person flow)"): ending a leave
 * before today is refused (403/422) for everyone; a real mistake is fixed by a manual balance adjustment.
 * Tagged: FAILS on d2b4500; the guard passes.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->team = lvTeam();
});

it('H-21: HR alone cannot shorten a leave into the past (refunding days already taken)', function () {
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-10', '2026-11-11', '2026-11-12']);
    Sanctum::actingAs($this->team['hr']);

    $status = $this->postJson("/api/v1/leave-requests/{$leave->id}/shorten", ['ends_on' => '2026-11-10'])->status();
    expect($status)->toBeIn([403, 422])
        ->and($leave->fresh()->ends_on->toDateString())->toBe('2026-11-12');
});

it('H-21 guard: HR may still shorten the future part of a leave', function () {
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-22', '2026-11-23', '2026-11-24']);
    Sanctum::actingAs($this->team['hr']);

    $this->postJson("/api/v1/leave-requests/{$leave->id}/shorten", ['ends_on' => '2026-11-22'])->assertOk();
});
