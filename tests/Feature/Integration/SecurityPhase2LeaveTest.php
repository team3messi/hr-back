<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Modules\Leave\Actions\ShortenLeaveRequest;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Workflow\Services\ApprovalEngine;

require_once dirname(__DIR__).'/Leave/Support/helpers.php';

/*
 * Regression tests around the security-audit specs H-17 / P-B09 / H-21 (tests/Security/Leave), for the cases the
 * specs do not cover.
 */
beforeEach(function () {
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
    $this->sick = lvType('sick');
});

describe('H-17: restricted leave types as seen by managers', function () {
    it('shows the manager plain "leave" (null id and code, no attachment_required) and HR the real type', function () {
        $leave = lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);

        Sanctum::actingAs($this->team['managerUser']);
        $this->getJson("/api/v1/leave-requests/{$leave->id}", ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('data.leave_type.id', null)
            ->assertJsonPath('data.leave_type.code', null)
            ->assertJsonPath('data.leave_type.name', 'Leave')
            ->assertJsonPath('data.attachment_required', null);

        Sanctum::actingAs($this->team['hr']);
        $this->getJson("/api/v1/leave-requests/{$leave->id}")->assertOk()->assertJsonPath('data.leave_type.code', 'sick');
    });

    it('lets a manager filter by a restricted type only on their own leave, and by other types as before', function () {
        lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
        $annual = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-11']);
        $own = lvRequest($this->team['manager'], $this->sick, ['2026-11-12']);
        Sanctum::actingAs($this->team['managerUser']);

        expect($this->getJson("/api/v1/leave-requests?leave_type_id={$this->sick->id}")->assertOk()->json('data.*.id'))->toBe([$own->id])
            ->and($this->getJson('/api/v1/leave-requests?leave_type_id='.lvType('annual')->id)->json('data.*.id'))->toBe([$annual->id]);

        Sanctum::actingAs($this->team['hr']);
        expect($this->getJson("/api/v1/leave-requests?leave_type_id={$this->sick->id}")->json('data'))->toHaveCount(2);
    });

    it('answers 404 to a manager asking for the balance history of a restricted type, but not to the employee or HR', function () {
        $url = "/api/v1/employees/{$this->team['employee']->id}/leave-balances/history?leave_type_id={$this->sick->id}&year=2026";

        Sanctum::actingAs($this->team['managerUser']);
        $this->getJson($url)->assertNotFound();
        $this->getJson("/api/v1/employees/{$this->team['employee']->id}/leave-balances/history?leave_type_id=".lvType('annual')->id.'&year=2026')->assertOk();

        foreach (['user', 'hr'] as $who) {
            Sanctum::actingAs($this->team[$who]);
            $this->getJson($url)->assertOk();
        }
    });

    it('keeps the restricted balances for the employee and HR', function () {
        foreach (['user', 'hr'] as $who) {
            Sanctum::actingAs($this->team[$who]);
            expect($this->getJson("/api/v1/employees/{$this->team['employee']->id}/leave-balances")->assertOk()->json('data.*.leave_type.code'))->toContain('sick');
        }
    });

    it('shows the manager their own step note on a restricted leave, but not HR\'s', function () {
        Sanctum::actingAs($this->team['user']);
        $id = $this->postJson('/api/v1/leave-requests', ['leave_type_id' => $this->sick->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22'])
            ->assertCreated()->json('data.id');
        $leave = LeaveRequest::query()->findOrFail($id);
        $engine = app(ApprovalEngine::class);
        $engine->approve($leave->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail(), $this->team['managerUser'], 'OK from me');
        $engine->approve($leave->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail(), $this->team['hr'], 'Hospital report');

        Sanctum::actingAs($this->team['managerUser']);
        $body = $this->getJson("/api/v1/leave-requests/{$id}")->assertOk()->getContent();
        expect($body)->toContain('OK from me')->not->toContain('Hospital report');

        Sanctum::actingAs($this->team['hr']);
        expect($this->getJson("/api/v1/leave-requests/{$id}")->getContent())->toContain('OK from me')->toContain('Hospital report');
    });
});

describe('H-21: shortening into the past', function () {
    it('lets HR remove days from today on (new end = yesterday) but not earlier', function () {
        $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20']);
        Sanctum::actingAs($this->team['hr']);

        $this->postJson("/api/v1/leave-requests/{$leave->id}/shorten", ['ends_on' => '2026-11-17'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->postJson("/api/v1/leave-requests/{$leave->id}/shorten", ['ends_on' => '2026-11-18'])->assertOk();

        expect($leave->fresh()?->ends_on->toDateString())->toBe('2026-11-18');
    });

    it('still lets the termination (no user) end a leave in the past', function () {
        $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-10', '2026-11-11', '2026-11-12']);

        app(ShortenLeaveRequest::class)->handle($leave, CarbonImmutable::parse('2026-11-10'), null);

        expect($leave->fresh()?->ends_on->toDateString())->toBe('2026-11-10');
    });
});

describe('H-17 / H-28 re-verification', function () {
    it('shows the restricted type and HR\'s note in the request history to the employee and HR, "Leave" to the manager', function () {
        lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
        $url = "/api/v1/employees/{$this->team['employee']->id}/request-history";

        Sanctum::actingAs($this->team['managerUser']);
        expect($this->getJson($url, ['Accept-Language' => 'en'])->assertOk()->json('data.0.title'))->toBe('Leave');

        foreach (['user', 'hr'] as $who) {
            Sanctum::actingAs($this->team[$who]);
            expect($this->getJson($url, ['Accept-Language' => 'en'])->json('data.0.title'))->toBe($this->sick->name_en);
        }
    });

    it('keeps the quote balance for the employee and for a non-restricted type quoted by the manager', function () {
        $body = ['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22'];

        Sanctum::actingAs($this->team['user']);
        expect($this->postJson('/api/v1/leave-requests/quote', [...$body, 'leave_type_id' => $this->sick->id])->assertOk()->json('data.balances'))->not->toBeNull();

        Sanctum::actingAs($this->team['managerUser']);
        expect($this->postJson('/api/v1/leave-requests/quote', [...$body, 'leave_type_id' => lvType('annual')->id])->assertOk()->json('data.balances'))->not->toBeNull();
    });

    it('still refunds today and future days when a holiday is added, never past ones', function () {
        $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-18', '2026-11-19', '2026-11-21']);
        Sanctum::actingAs($this->team['hr']);

        $this->postJson('/api/v1/holidays', ['name_ar' => 'عطلة', 'starts_on' => '2026-11-18', 'ends_on' => '2026-11-21'])->assertCreated();

        $active = LeaveRequestDay::query()->where('leave_request_id', $leave->id)->orderBy('date')
            ->get()->mapWithKeys(fn ($d): array => [$d->date->toDateString() => $d->is_active])->all();
        expect($active)->toBe(['2026-11-18' => true, '2026-11-19' => false, '2026-11-21' => false]);
    });
});
