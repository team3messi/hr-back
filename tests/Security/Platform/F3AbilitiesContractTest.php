<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (F3, the decisions item 5 and the API contract (docs/DECISIONS.md)). The permanent "flag ⇔ endpoint"
 * contract test. Every record resource carries `abilities: {key: bool}`; the key is the last path segment of an action
 * route on that record (hyphens → underscores), PATCH/PUT on the record → `update`, DELETE → `delete`, GET of an owned
 * sub-resource → `view_<segment>`. Every key is present on every row for every viewer. `true` ⇔ calling the route now
 * with a VALID body answers 2xx; `false` ⇔ 403 / 404 / a 422 from the record's state (409 tolerated). A 422 caused
 * only by an invalid body never makes a flag false.
 *
 * Scenario: for each resource family, records are built in their main states on the CoreWorld fixture; for each actor
 * account (subject/requester, colleague, department head, HR, a second HR, CEO, Deputy CEO, system admin, storekeeper
 * as relevant) the harness (F3AbilitiesHarness.php) reads `data.abilities` from the show endpoint (or the list row for
 * families without a show route, and checks the list row against the show where both exist), then calls EVERY action
 * route with a valid body, each in its own savepoint, and asserts flag === (status is 2xx).
 * SAFE behaviour: no drift in either direction, for every family × state × actor × action below.
 *
 * Harness self-checks ("ok"/"no" per scenario) pin a few documented outcomes (e.g. the requester may withdraw their own
 * pending leave) so a wrong body or setup is reported as such and cannot hide as "flag false + 422".
 *
 * contract notes (contract silent):
 * - Families without a show route (approval steps via GET approvals/inbox, termination requests, password-reset
 * requests, quarantined punches, schedule overrides) carry `abilities` on each list row.
 * - Approval-step abilities live on the inbox row (`data[].abilities`), keys `approve` / `reject`.
 * - Keys derived by the the API contract (docs/DECISIONS.md) rule also for routes the task list does not name: `signed_copy`, `view_pdf_link`
 * (warnings, thank-you letters), `attachments` (handovers), `view_messages` / `messages` / `view_attachments` /
 * `attachments` (complaints).
 * - The "valid body" of an action whose body selects a target or a level is the natural next step for the record
 * (e.g. complaint `raise` → the next level up; `assign` → another current handler; `reassign` → another eligible
 * evaluator); when no such target exists for the record's state, the flag must be false.
 * Tagged: FAILS today because no resource carries `abilities` yet.
 */

use Database\Seeders\HrContentSeeder;
use Database\Seeders\LeaveSetupSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\DiscloseComplaint;
use Modules\Complaints\Actions\ForwardComplaint;
use Modules\Complaints\Actions\TakeComplaint;
use Modules\Complaints\Models\Complaint;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Actions\DecideTerminationRequest;
use Modules\Employees\Actions\SubmitTerminationRequest;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveRequest;
use Modules\Letters\Models\Warning;
use Modules\Memos\Models\Memo;
use Modules\Performance\Actions\AcknowledgeEvaluation;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Actions\ExcludeEvaluation;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Enums\Grade;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;
use Modules\Store\Actions\SubmitItemRequest;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\HandoverService;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Services\ApprovalEngine;
use Tests\Feature\Complaints\Core\Support\CoreWorld;
use Tests\Feature\Performance\Support\PerfWorld;

require_once __DIR__.'/F3AbilitiesHarness.php';
require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';
require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    Notification::fake();
});

/** The pending approval step of a request (leave, need, correction, item request, memo). */
function f3PendingStepId(object $subject): string
{
    return (string) $subject->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail()->id;
}

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
it('F3: leave requests, approval steps, corrections, administrative needs, fault reports and termination requests: every flag matches its endpoint', function () {
    $this->travelTo('2026-11-19 10:00:00'); // Thursday (Friday is the weekend)
    lvSetup();
    $w = CoreWorld::build();
    Employee::query()->update(['hire_date' => '2020-01-01']);
    $annual = lvType('annual')->id;

    $leave = function (string $from, string $to) use ($w, $annual): LeaveRequest {
        $id = f3Do($this, $w->employee, 'POST', '/api/v1/leave-requests', ['leave_type_id' => $annual, 'starts_on' => $from, 'ends_on' => $to])->json('data.id');

        return LeaveRequest::query()->findOrFail($id);
    };
    $pending = $leave('2026-11-22', '2026-11-24');
    $approved = $leave('2026-11-29', '2026-12-01');
    lvApprove($approved, $w->itManager);
    lvApprove($approved->refresh(), $w->hr);
    $rejected = $leave('2026-12-06', '2026-12-07');
    lvReject($rejected, $w->itManager);
    $atHr = $leave('2026-12-08', '2026-12-09');
    lvApprove($atHr, $w->itManager);

    $leaveActors = ['employee' => $w->employee, 'colleague' => $w->colleague, 'itManager' => $w->itManager, 'gmManager' => $w->gmManager,
        'hr' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin];
    $leaveActions = fn (string $shortenTo) => [
        ['POST', 'withdraw', fn () => []],
        ['POST', 'cancel', fn () => []],
        ['POST', 'shorten', fn () => ['ends_on' => $shortenTo]],
        ['POST', 'attachments', fn () => ['file' => f3Pdf()]],
    ];
    $leaveScenario = fn (string $state, LeaveRequest $r, string $shortenTo, array $ok = [], array $no = []) => [
        'family' => 'leave_requests', 'state' => $state, 'base' => "/api/v1/leave-requests/{$r->id}",
        'show' => "/api/v1/leave-requests/{$r->id}", 'list' => ['/api/v1/leave-requests?per_page=100', $r->id],
        'actions' => $leaveActions($shortenTo), 'actors' => $leaveActors, 'ok' => $ok, 'no' => $no,
    ];

    $stepScenario = fn (string $state, string $stepId, array $ok, array $no) => [
        'family' => 'approval_steps', 'state' => $state, 'base' => "/api/v1/approval-steps/{$stepId}",
        'list' => ['/api/v1/approvals/inbox?per_page=100', fn (array $row) => ($row['step']['id'] ?? null) === $stepId],
        'actions' => [['POST', 'approve', fn () => []], ['POST', 'reject', fn () => ['reason' => 'No']]],
        'actors' => ['itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'employee' => $w->employee, 'gmManager' => $w->gmManager, 'ceo' => $w->ceo],
        'ok' => $ok, 'no' => $no,
    ];

    $correction = FingerprintCorrection::factory()->create(['employee_id' => $w->employee->employee_id, 'date' => '2026-11-18',
        'requested_in' => '08:00', 'requested_out' => '16:00', 'submitted_by_user_id' => $w->employee->id]);
    app(ApprovalEngine::class)->submit($correction, $w->employee);
    $correctionDone = FingerprintCorrection::factory()->create(['employee_id' => $w->employee->employee_id, 'date' => '2026-11-17',
        'requested_in' => '08:00', 'requested_out' => '16:00', 'submitted_by_user_id' => $w->employee->id, 'status' => CorrectionStatus::Approved]);

    $needId = f3Do($this, $w->employee, 'POST', '/api/v1/administrative-needs', ['title' => 'Chair', 'description' => 'Broken chair'])->json('data.id');
    $needDone = AdministrativeNeed::factory()->status(AdministrativeNeedStatus::Completed)->create(['employee_id' => $w->employee->employee_id, 'submitted_by_user_id' => $w->employee->id]);

    $faultOpen = FaultReport::factory()->forReporter(CoreWorld::employeeOf($w->employee))->create();
    $faultDone = FaultReport::factory()->forReporter(CoreWorld::employeeOf($w->employee))->status(FaultStatus::Resolved)->create();

    $termPending = app(SubmitTerminationRequest::class)->handle(CoreWorld::employeeOf($w->admin), '2026-11-19', 'End of service', $w->hr);

    $simple = fn (string $family, string $state, string $base, string $show, string $list, string $id, array $actions, array $actors, array $ok = [], array $no = []) => [
        'family' => $family, 'state' => $state, 'base' => $base, 'show' => $show, 'list' => [$list, $id],
        'actions' => $actions, 'actors' => $actors, 'ok' => $ok, 'no' => $no,
    ];
    $reqActors = ['employee' => $w->employee, 'colleague' => $w->colleague, 'itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'sysadmin' => $w->sysadmin];
    $termActors = ['hr' => $w->hr, 'admin (subject)' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin, 'employee' => $w->employee];
    $termActions = [['POST', 'approve', fn () => []], ['POST', 'reject', fn () => ['note' => 'No']], ['POST', 'cancel', fn () => []]];

    $scenarios = [
        $leaveScenario('pending', $pending, '2026-11-23', ['withdraw' => ['employee'], 'attachments' => ['employee']], ['withdraw' => ['hr', 'colleague'], 'cancel' => ['employee']]),
        $leaveScenario('approved', $approved->refresh(), '2026-11-30', ['cancel' => ['employee', 'hr'], 'shorten' => ['hr', 'admin']], ['withdraw' => ['employee'], 'shorten' => ['employee']]),
        $leaveScenario('rejected', $rejected->refresh(), '2026-12-06', [], ['withdraw' => ['employee'], 'cancel' => ['employee']]),
        $stepScenario('leave step 1 (department head)', f3PendingStepId($pending), ['approve' => ['itManager'], 'reject' => ['itManager']], ['approve' => ['hr', 'employee', 'gmManager']]),
        $stepScenario('leave step 2 (HR)', f3PendingStepId($atHr->refresh()), ['approve' => ['hr', 'admin'], 'reject' => ['admin']], ['approve' => ['itManager', 'employee']]),
        $simple('fingerprint_corrections', 'pending', "/api/v1/attendance/corrections/{$correction->id}", "/api/v1/attendance/corrections/{$correction->id}",
            '/api/v1/attendance/corrections?per_page=100', $correction->id, [['POST', 'withdraw', fn () => []]], $reqActors, ['withdraw' => ['employee']], ['withdraw' => ['itManager', 'hr']]),
        $simple('fingerprint_corrections', 'approved', "/api/v1/attendance/corrections/{$correctionDone->id}", "/api/v1/attendance/corrections/{$correctionDone->id}",
            '/api/v1/attendance/corrections?per_page=100', $correctionDone->id, [['POST', 'withdraw', fn () => []]], $reqActors, [], ['withdraw' => ['employee']]),
        $simple('administrative_needs', 'pending', "/api/v1/administrative-needs/{$needId}", "/api/v1/administrative-needs/{$needId}",
            '/api/v1/administrative-needs?per_page=100', $needId, [['POST', 'withdraw', fn () => []]], $reqActors, ['withdraw' => ['employee']], ['withdraw' => ['itManager', 'admin']]),
        $simple('administrative_needs', 'completed', "/api/v1/administrative-needs/{$needDone->id}", "/api/v1/administrative-needs/{$needDone->id}",
            '/api/v1/administrative-needs?per_page=100', $needDone->id, [['POST', 'withdraw', fn () => []]], $reqActors, [], ['withdraw' => ['employee']]),
        $simple('fault_reports', 'open', "/api/v1/fault-reports/{$faultOpen->id}", "/api/v1/fault-reports/{$faultOpen->id}",
            '/api/v1/fault-reports?per_page=100', $faultOpen->id, [['POST', 'status', fn () => ['status' => 'in_progress']]], $reqActors, ['status' => ['hr', 'admin']], ['status' => ['employee', 'itManager']]),
        $simple('fault_reports', 'resolved', "/api/v1/fault-reports/{$faultDone->id}", "/api/v1/fault-reports/{$faultDone->id}",
            '/api/v1/fault-reports?per_page=100', $faultDone->id, [['POST', 'status', fn () => ['status' => 'in_progress']]], $reqActors, [], ['status' => ['hr']]),
        [
            'family' => 'termination_requests', 'state' => 'pending (subject: a second HR member)', 'base' => "/api/v1/termination-requests/{$termPending->id}",
            'list' => ['/api/v1/termination-requests?per_page=100', $termPending->id], 'actions' => $termActions, 'actors' => $termActors,
            'ok' => ['approve' => ['ceo', 'deputy'], 'reject' => ['ceo', 'deputy'], 'cancel' => ['hr']], 'no' => ['approve' => ['hr'], 'cancel' => ['ceo']],
        ],
    ];

    // A decided termination request: the Deputy CEO is a protected account, so terminating them makes a request; the CEO rejects it.
    $termDecided = app(SubmitTerminationRequest::class)->handle(CoreWorld::employeeOf($w->deputy), '2026-11-19', 'x', $w->hr);
    app(DecideTerminationRequest::class)->reject($termDecided, $w->ceo, 'No');
    $scenarios[] = [
        'family' => 'termination_requests', 'state' => 'rejected', 'base' => "/api/v1/termination-requests/{$termDecided->id}",
        'list' => ['/api/v1/termination-requests?per_page=100', $termDecided->id], 'actions' => $termActions,
        'actors' => ['hr' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'sysadmin' => $w->sysadmin],
        'no' => ['approve' => ['ceo'], 'cancel' => ['hr']],
    ];

    f3Assert($this, 'requests & approvals', $scenarios, 200);
});

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
it('F3: item requests, handovers, custody, attendance devices, quarantined punches and schedule overrides: every flag matches its endpoint', function () {
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $this->seed(LeaveSetupSeeder::class);
    $keeper = CoreWorld::user($w->ops, ['storekeeper']);
    $paper = StoreItem::factory()->create();
    stStock($paper, '20');

    $submit = fn (): ItemRequest => app(SubmitItemRequest::class)->handle($w->employee, CoreWorld::employeeOf($w->employee), null, [['item_id' => $paper->id, 'quantity' => '3']], null);
    $atManager = $submit();
    $atHr = $submit();
    stApprove($atHr, $w->itManager);
    $approved = $submit();
    stApprove($approved, $w->itManager);
    stApprove($approved->refresh(), $w->hr);
    $partial = $submit();
    stApprove($partial, $w->itManager);
    stApprove($partial->refresh(), $w->hr);
    app(HandoverService::class)->forRequest($partial->refresh(), [['line_id' => $partial->lines()->firstOrFail()->id, 'quantity' => '1', 'unit_ids' => []]], $keeper, null);

    $storeActors = ['employee' => $w->employee, 'colleague' => $w->colleague, 'itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'storekeeper' => $keeper, 'ceo' => $w->ceo];
    $irScenario = function (string $state, ItemRequest $r, array $ok, array $no) use ($storeActors): array {
        $line = $r->lines()->firstOrFail()->id;

        return [
            'family' => 'item_requests', 'state' => $state, 'base' => "/api/v1/item-requests/{$r->id}",
            'show' => "/api/v1/item-requests/{$r->id}", 'list' => ['/api/v1/item-requests?per_page=100', $r->id],
            'actions' => [
                ['POST', 'withdraw', fn () => []],
                ['POST', 'close', fn () => ['note' => 'Not available']],
                ['PATCH', 'lines', fn () => ['lines' => [['line_id' => $line, 'quantity' => '1']]]],
                ['POST', 'handovers', fn () => ['lines' => [['line_id' => $line, 'quantity' => '1']]]],
            ],
            'actors' => $storeActors, 'ok' => $ok, 'no' => $no,
        ];
    };

    $chair = StoreItem::factory()->returnable()->create();
    stStock($chair, '5');
    $line = fn () => [['item_id' => $chair->id, 'quantity' => '1', 'unit_ids' => []]];
    $hOpen = app(HandoverService::class)->direct(RecipientType::Employee, $w->employee->employee_id, null, $line(), $keeper, 'Kit', null);
    $hAcked = app(HandoverService::class)->direct(RecipientType::Employee, $w->employee->employee_id, null, $line(), $keeper, 'Kit', null);
    // Storekeeper handovers are acknowledged at creation (K2, 2026-11-25): the open one is made unacknowledged by hand.
    $hOpen->forceFill(['acknowledged_at' => null])->save();
    $hoScenario = fn (string $state, string $id, array $ok, array $no) => [
        'family' => 'handovers', 'state' => $state, 'base' => "/api/v1/handovers/{$id}", 'show' => "/api/v1/handovers/{$id}",
        'list' => ['/api/v1/handovers?per_page=100', $id],
        'actions' => [['POST', 'acknowledge', fn () => []], ['POST', 'attachments', fn () => ['file' => f3Pdf()]]],
        'actors' => $storeActors, 'ok' => $ok, 'no' => $no,
    ];

    $cOpen = makeCustody(CoreWorld::employeeOf($w->employee), '3');
    $cHr = makeCustody(CoreWorld::employeeOf($w->hr), '3');
    $cClosed = CustodyRecord::factory()->heldBy(CoreWorld::employeeOf($w->employee))->closed(CustodyStatus::Returned)->create();
    $custodyScenario = fn (string $state, CustodyRecord $c, array $actors, array $ok, array $no) => [
        'family' => 'custody', 'state' => $state, 'base' => "/api/v1/custody/{$c->id}", 'show' => "/api/v1/custody/{$c->id}",
        'actions' => [
            ['POST', 'return', fn () => ['quantity' => '1', 'condition' => 'good']],
            ['POST', 'transfer', fn () => ['to_type' => 'employee', 'to_id' => $w->colleague->employee_id]],
            ['POST', 'write-off', fn () => ['quantity' => '1', 'reason' => 'Lost']],
        ],
        'actors' => $actors, 'ok' => $ok, 'no' => $no,
    ];
    $custodyActors = ['employee' => $w->employee, 'colleague' => $w->colleague, 'itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'storekeeper' => $keeper];

    $ips = ['allowed_ips' => ['203.0.113.10'], 'registered_by_user_id' => $w->hr->id, 'allowed_ips_changed_by_user_id' => $w->hr->id];
    $devPending = AttendanceDevice::factory()->pending()->create($ips);
    $devApproved = AttendanceDevice::factory()->create(['allowed_ips' => ['203.0.113.11'], 'registered_by_user_id' => $w->hr->id, 'allowed_ips_changed_by_user_id' => $w->hr->id]);
    $attActors = ['hr (registrant)' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin, 'employee' => $w->employee];
    $devScenario = fn (string $state, AttendanceDevice $d, array $ok, array $no) => [
        'family' => 'attendance_devices', 'state' => $state, 'base' => "/api/v1/attendance/devices/{$d->id}", 'show' => "/api/v1/attendance/devices/{$d->id}",
        'list' => ['/api/v1/attendance/devices?per_page=100', $d->id],
        'actions' => [['PATCH', '', fn () => ['name' => 'Back door']], ['POST', 'approve', fn () => []]],
        'actors' => $attActors, 'ok' => $ok, 'no' => $no,
    ];

    $punch = fn (string $reason, string $at) => AttendancePunch::factory()->create(['employee_id' => $w->employee->employee_id, 'device_id' => $devApproved->id,
        'punched_at' => $at, 'quarantined_at' => now(), 'quarantine_reason' => $reason]);
    $pBackdated = $punch('backdated', '2026-11-10 08:00:00');
    $pDevicePending = $punch('device_pending', '2026-11-11 08:00:00');
    $qScenario = fn (string $state, AttendancePunch $p, array $ok, array $no) => [
        'family' => 'quarantined_punches', 'state' => $state, 'base' => "/api/v1/attendance/quarantined-punches/{$p->id}",
        'list' => ['/api/v1/attendance/quarantined-punches?per_page=100', $p->id],
        'actions' => [['POST', 'release', fn () => ['reason' => 'Checked']], ['POST', 'void', fn () => ['reason' => 'Checked']]],
        'actors' => $attActors, 'ok' => $ok, 'no' => $no,
    ];

    $oFuture = ScheduleOverride::factory()->create(['approval_status' => 'approved']);
    $oPending = ScheduleOverride::factory()->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-11-20', 'approval_status' => 'pending', 'requested_by_user_id' => $w->hr->id]);
    $oScenario = fn (string $state, ScheduleOverride $o, array $ok, array $no) => [
        'family' => 'schedule_overrides', 'state' => $state, 'base' => "/api/v1/schedule-overrides/{$o->id}",
        'list' => ['/api/v1/schedule-overrides?per_page=100', $o->id],
        'actions' => [['PATCH', '', fn () => ['name_ar' => 'دوام معدل']], ['DELETE', ''], ['POST', 'approve', fn () => []]],
        'actors' => ['hr (requester)' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin, 'employee' => $w->employee],
        'ok' => $ok, 'no' => $no,
    ];

    f3Assert($this, 'store, custody & attendance', [
        $irScenario('pending at the department head', $atManager, ['withdraw' => ['employee']], ['lines' => ['itManager'], 'withdraw' => ['hr']]),
        $irScenario('pending at HR (final step)', $atHr->refresh(), ['lines' => ['hr']], ['lines' => ['employee']]),
        $irScenario('approved', $approved->refresh(), ['handovers' => ['storekeeper'], 'close' => ['hr']], ['withdraw' => ['employee'], 'close' => ['storekeeper'], 'handovers' => ['hr']]),
        $irScenario('partially handed over', $partial->refresh(), ['handovers' => ['storekeeper'], 'close' => ['admin']], ['withdraw' => ['employee']]),
        $hoScenario('unacknowledged', $hOpen->id, ['acknowledge' => ['employee'], 'attachments' => ['storekeeper']], ['acknowledge' => ['hr', 'storekeeper'], 'attachments' => ['employee']]),
        $hoScenario('acknowledged', $hAcked->id, [], ['acknowledge' => ['employee']]),
        $custodyScenario('open (employee)', $cOpen, $custodyActors, ['return' => ['storekeeper'], 'transfer' => ['storekeeper'], 'write_off' => ['hr']], ['return' => ['hr', 'employee'], 'write_off' => ['storekeeper']]),
        $custodyScenario('open (held by an HR member)', $cHr, $custodyActors, ['write_off' => ['admin']], ['write_off' => ['hr']]),
        $custodyScenario('returned', $cClosed, $custodyActors, [], ['return' => ['storekeeper'], 'write_off' => ['hr']]),
        $devScenario('pending (registered by hr)', $devPending, ['update' => ['hr', 'admin'], 'approve' => ['admin']], ['approve' => ['hr (registrant)', 'sysadmin', 'employee']]),
        $devScenario('approved', $devApproved, ['update' => ['admin']], ['update' => ['employee']]),
        $qScenario('backdated (device registered by hr)', $pBackdated, ['release' => ['admin'], 'void' => ['admin']], ['release' => ['hr (registrant)', 'employee']]),
        $qScenario('device_pending', $pDevicePending, ['void' => ['admin']], ['release' => ['admin']]),
        $oScenario('future, approved', $oFuture, ['update' => ['hr'], 'delete' => ['admin']], ['update' => ['employee']]),
        $oScenario('past, pending (requested by hr)', $oPending->refresh(), ['approve' => ['admin']], ['approve' => ['hr (requester)', 'sysadmin']]),
    ], 200);
});

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
it('F3: warnings and thank-you letters: every flag matches its endpoint', function () {
    $this->travelTo('2026-11-22 10:00:00'); // Sunday
    $w = CoreWorld::build();
    $this->seed(HrContentSeeder::class);

    // One subject per warning (all in IT, under $itManager), so no case depends on another.
    $warning = function (string $upTo) use ($w): array {
        $subject = CoreWorld::user($w->it);
        $id = f3Do($this, $w->itManager, 'POST', '/api/v1/warnings', ['employee_id' => $subject->employee_id, 'incident_date' => '2026-11-20', 'description' => 'Late again'])->json('data.id');
        $steps = [
            'recorded' => fn () => f3Do($this, $w->hr, 'POST', "/api/v1/warnings/{$id}/record"),
            'awaiting_proposal' => fn () => f3Do($this, $subject, 'POST', "/api/v1/warnings/{$id}/respond", ['response' => 'I was ill']),
            'proposed' => function () use ($w, $id) {
                f3Do($this, $w->hr, 'POST', "/api/v1/warnings/{$id}/propose", ['level' => 'warning', 'proposal_text' => 'A written warning']);
                // V47: HR issues alone now; the Deputy's decision still covers a case left in `proposed` from before.
                Warning::query()->whereKey($id)->update(['status' => 'proposed', 'number' => null, 'decision' => null, 'decided_at' => null]);
            },
            'approved' => fn () => f3Do($this, $w->deputy, 'POST', "/api/v1/warnings/{$id}/decide", ['decision' => 'approved']),
            'informed' => fn () => f3Do($this, $w->hr, 'POST', "/api/v1/warnings/{$id}/inform"),
        ];
        foreach ($steps as $state => $step) {
            if ($upTo === 'recommended') {
                break;
            }
            $step();
            if ($state === $upTo) {
                break;
            }
        }

        return [$id, $subject];
    };
    $wActions = [
        ['POST', 'record', fn () => []],
        ['POST', 'dismiss', fn () => ['reason' => 'Not needed']],
        ['POST', 'respond', fn () => ['response' => 'My explanation']],
        ['POST', 'propose', fn () => ['level' => 'warning', 'proposal_text' => 'A written warning']],
        ['POST', 'decide', fn () => ['decision' => 'approved']],
        ['POST', 'inform', fn () => []],
        ['POST', 'signed-copy', fn () => ['file' => f3Pdf('signed.pdf')]],
        ['GET', 'pdf-link'],
    ];
    $wScenario = function (string $state, array $ok, array $no) use ($w, $warning, $wActions): array {
        [$id, $subject] = $warning($state);

        return [
            'family' => 'warnings', 'state' => $state, 'base' => "/api/v1/warnings/{$id}", 'show' => "/api/v1/warnings/{$id}",
            'list' => ['/api/v1/warnings?per_page=100', $id], 'actions' => $wActions,
            'actors' => ['subject' => $subject, 'colleague' => $w->colleague, 'itManager (recommender)' => $w->itManager, 'gmManager' => $w->gmManager,
                'hr' => $w->hr, 'admin' => $w->admin, 'deputy' => $w->deputy, 'ceo' => $w->ceo, 'sysadmin' => $w->sysadmin],
            'ok' => $ok, 'no' => $no,
        ];
    };

    $letter = fn (User $recipient) => f3Do($this, $w->hr, 'POST', '/api/v1/thank-you-letters', ['employee_id' => $recipient->employee_id, 'subject' => 'Thank you', 'reason' => 'Great work'])->json('data.id');
    $tDraft = $letter($w->employee);
    $tIssued = $letter($w->colleague);
    f3Do($this, $w->ceo, 'POST', "/api/v1/thank-you-letters/{$tIssued}/approve");
    $tCancelled = $letter($w->opsWorker);
    f3Do($this, $w->hr, 'POST', "/api/v1/thank-you-letters/{$tCancelled}/cancel");
    $tActions = [
        ['PATCH', '', fn () => ['subject' => 'Thank you (edited)']],
        ['POST', 'cancel', fn () => []],
        ['POST', 'approve', fn () => []],
        ['POST', 'acknowledge', fn () => []],
        ['POST', 'signed-copy', fn () => ['file' => f3Pdf('signed.pdf')]],
        ['GET', 'pdf-link'],
    ];
    $tScenario = fn (string $state, string $id, User $recipient, array $ok, array $no) => [
        'family' => 'thank_you_letters', 'state' => $state, 'base' => "/api/v1/thank-you-letters/{$id}", 'show' => "/api/v1/thank-you-letters/{$id}",
        'list' => ['/api/v1/thank-you-letters?per_page=100', $id], 'actions' => $tActions,
        'actors' => ['recipient' => $recipient, 'itManager' => $w->itManager, 'hr (drafter)' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'hrStaff' => $w->hrStaff],
        'ok' => $ok, 'no' => $no,
    ];

    f3Assert($this, 'letters', [
        $wScenario('recommended', ['record' => ['hr'], 'dismiss' => ['admin']], ['record' => ['itManager (recommender)', 'deputy'], 'decide' => ['itManager (recommender)'], 'respond' => ['subject']]),
        $wScenario('recorded', ['respond' => ['subject']], ['respond' => ['hr'], 'record' => ['hr']]),
        $wScenario('awaiting_proposal', ['propose' => ['hr']], ['propose' => ['subject', 'deputy']]),
        $wScenario('proposed', ['decide' => ['deputy']], ['decide' => ['hr', 'admin', 'itManager (recommender)', 'subject']]),
        $wScenario('approved', ['inform' => ['hr']], ['inform' => ['deputy'], 'decide' => ['deputy']]),
        $wScenario('informed', ['signed_copy' => ['hr'], 'view_pdf_link' => ['subject', 'hr']], ['inform' => ['hr']]),
        $tScenario('draft', $tDraft, $w->employee, ['update' => ['hr (drafter)', 'ceo'], 'cancel' => ['admin'], 'approve' => ['ceo']], ['approve' => ['hr (drafter)', 'deputy'], 'acknowledge' => ['recipient']]),
        $tScenario('issued', $tIssued, $w->colleague, ['acknowledge' => ['recipient'], 'signed_copy' => ['hr (drafter)']], ['update' => ['hr (drafter)'], 'approve' => ['ceo'], 'acknowledge' => ['hr (drafter)']]),
        $tScenario('cancelled', $tCancelled, $w->opsWorker, [], ['update' => ['hr (drafter)'], 'approve' => ['ceo']]),
    ], 200);
});

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
it('F3: contract renewals, evaluations, circulars, memos and issues: every flag matches its endpoint', function () {
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $w = CoreWorld::build();
    $this->seed([HrContentSeeder::class, LeaveSetupSeeder::class]);
    Employee::query()->update(['hire_date' => '2025-01-01']);

    // Contract renewals: one case per subject, advanced to the wanted state.
    foreach ([$w->employee, $w->colleague, $w->opsWorker] as $u) {
        Contract::factory()->create(['employee_id' => $u->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    }
    app(ProcessContractRenewals::class)->handle();
    $case = fn (User $u): string => (string) ContractRenewalCase::query()->where('employee_id', $u->employee_id)->firstOrFail()->id;
    $rAwaitingRec = $case($w->employee);
    $rAwaitingDecision = $case($w->colleague);
    f3Do($this, $w->hr, 'POST', "/api/v1/contract-renewals/{$rAwaitingDecision}/recommend", ['recommendation' => 'renew']);
    $rDecided = $case($w->opsWorker);
    f3Do($this, $w->hr, 'POST', "/api/v1/contract-renewals/{$rDecided}/recommend", ['recommendation' => 'renew']);
    f3Do($this, $w->deputy, 'POST', "/api/v1/contract-renewals/{$rDecided}/decide", ['decision' => 'renew']);
    $rScenario = fn (string $state, string $id, User $subject, array $ok, array $no) => [
        'family' => 'contract_renewals', 'state' => $state, 'base' => "/api/v1/contract-renewals/{$id}", 'show' => "/api/v1/contract-renewals/{$id}",
        'list' => ['/api/v1/contract-renewals?per_page=100', $id],
        'actions' => [['POST', 'recommend', fn () => ['recommendation' => 'renew']], ['POST', 'decide', fn () => ['decision' => 'renew']], ['POST', 'inform', fn () => []]],
        'actors' => ['subject' => $subject, 'itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'deputy' => $w->deputy, 'ceo' => $w->ceo, 'sysadmin' => $w->sysadmin],
        'ok' => $ok, 'no' => $no,
    ];

    // Evaluations (November 2026 cycle).
    $cycle = PerfWorld::open();
    $grades = PerfWorld::grades($cycle, Grade::Good);
    $eDraft = PerfWorld::formOf($w->employee, $cycle);
    app(SaveEvaluationScores::class)->handle($eDraft, $w->itManager, $grades);
    $eSubmitted = PerfWorld::formOf($w->colleague, $cycle);
    app(SaveEvaluationScores::class)->handle($eSubmitted, $w->itManager, $grades);
    app(SubmitEvaluation::class)->handle($eSubmitted->refresh(), $w->itManager);
    $eCommented = PerfWorld::formOf($w->itManager, $cycle); // evaluated by $gmManager
    app(SaveEvaluationScores::class)->handle($eCommented, $w->gmManager, $grades);
    app(SubmitEvaluation::class)->handle($eCommented->refresh(), $w->gmManager);
    app(AcknowledgeEvaluation::class)->handle($eCommented->refresh(), $w->itManager);
    app(CommentOnEvaluation::class)->handle($eCommented->refresh(), $w->itManager, 'I disagree', true);
    $eExcluded = PerfWorld::formOf($w->hrStaff, $cycle); // evaluated by $hr (head of HRD)
    app(ExcludeEvaluation::class)->handle($eExcluded, $w->hr, 'On leave');
    $scores = ['scores' => array_map(fn ($id) => ['criterion_id' => $id, 'grade' => 4], $cycle->criterionIds())];
    $eScenario = fn (string $state, string $id, array $actors, string $reassignTo, array $ok, array $no) => [
        'family' => 'evaluations', 'state' => $state, 'base' => "/api/v1/evaluations/{$id}", 'show' => "/api/v1/evaluations/{$id}",
        'list' => ['/api/v1/evaluations?scope=all&per_page=100', $id],
        'actions' => [
            ['PUT', 'scores', fn () => $scores],
            ['POST', 'submit', fn () => []],
            ['POST', 'exclude', fn () => ['reason' => 'Long leave']],
            ['POST', 'reopen', fn () => ['reason' => 'Mistake']],
            ['POST', 'reassign', fn () => ['evaluator_employee_id' => $reassignTo]],
            ['POST', 'acknowledge', fn () => []],
            ['POST', 'comment', fn () => ['comment' => 'Fair']],
            ['POST', 'hr-response', fn () => ['response' => 'Noted']],
        ],
        'actors' => $actors + ['hr' => $w->hr, 'admin' => $w->admin, 'deputy' => $w->deputy, 'ceo' => $w->ceo, 'sysadmin' => $w->sysadmin],
        'ok' => $ok, 'no' => $no,
    ];

    // Circulars.
    $circular = fn () => f3Do($this, $w->itManager, 'POST', '/api/v1/circulars', ['scope' => 'department', 'department_id' => $w->it->id,
        'requires_acknowledgment' => true, 'title' => 'Working hours', 'body' => 'From 8 o\'clock.'])->json('data.id');
    $cLive = $circular();
    $cWithdrawn = $circular();
    f3Do($this, $w->itManager, 'POST', "/api/v1/circulars/{$cWithdrawn}/withdraw", ['reason' => 'Mistake']);
    $cScenario = fn (string $state, string $id, array $ok, array $no) => [
        'family' => 'circulars', 'state' => $state, 'base' => "/api/v1/circulars/{$id}", 'show' => "/api/v1/circulars/{$id}",
        'list' => ['/api/v1/circulars?box=all&per_page=100', $id],
        'actions' => [['POST', 'acknowledge', fn () => []], ['POST', 'withdraw', fn () => ['reason' => 'Outdated']], ['GET', 'recipients']],
        'actors' => ['recipient' => $w->employee, 'colleague (recipient)' => $w->colleague, 'itManager (author)' => $w->itManager, 'gmManager' => $w->gmManager,
            'hr' => $w->hr, 'admin' => $w->admin, 'opsWorker' => $w->opsWorker, 'sysadmin' => $w->sysadmin],
        'ok' => $ok, 'no' => $no,
    ];

    // Memos and issues.
    $memo = fn () => f3Do($this, $w->employee, 'POST', '/api/v1/memos', ['type' => 'problem', 'subject' => 'Printer', 'body' => 'The printer is broken'])->json('data.id');
    $convert = function (string $memoId) use ($w): string {
        $m = Memo::query()->findOrFail($memoId);
        app(ApprovalEngine::class)->approve($m->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail(), $w->itManager);
        app(ApprovalEngine::class)->approve($m->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail(), $w->hr);

        return (string) $m->refresh()->converted_issue_id;
    };
    $mPending = $memo();
    $mConverted = $memo();
    $iOpen = $convert($mConverted);
    $iResolved = $convert($memo());
    f3Do($this, $w->hr, 'POST', "/api/v1/issues/{$iResolved}/status", ['status' => 'resolved']);
    $memoActors = ['employee' => $w->employee, 'colleague' => $w->colleague, 'itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin];
    $mScenario = fn (string $state, string $id, array $ok, array $no) => [
        'family' => 'memos', 'state' => $state, 'base' => "/api/v1/memos/{$id}", 'show' => "/api/v1/memos/{$id}",
        'list' => ['/api/v1/memos?per_page=100', $id], 'actions' => [['POST', 'withdraw', fn () => []]], 'actors' => $memoActors, 'ok' => $ok, 'no' => $no,
    ];
    $iScenario = fn (string $state, string $id, array $ok, array $no) => [
        'family' => 'issues', 'state' => $state, 'base' => "/api/v1/issues/{$id}", 'show' => "/api/v1/issues/{$id}",
        'list' => ['/api/v1/issues?per_page=100', $id], 'actions' => [['POST', 'status', fn () => ['status' => 'in_progress']]], 'actors' => $memoActors, 'ok' => $ok, 'no' => $no,
    ];

    f3Assert($this, 'renewals, evaluations & communication', [
        $rScenario('awaiting_recommendation', $rAwaitingRec, $w->employee, ['recommend' => ['hr']], ['decide' => ['deputy'], 'recommend' => ['deputy', 'itManager']]),
        $rScenario('awaiting_decision', $rAwaitingDecision, $w->colleague, ['decide' => ['deputy'], 'recommend' => ['admin']], ['decide' => ['hr', 'admin', 'ceo'], 'inform' => ['hr']]),
        $rScenario('decided', $rDecided, $w->opsWorker, ['inform' => ['hr']], ['recommend' => ['hr'], 'decide' => ['deputy']]),
        $eScenario('draft (scored)', $eDraft->id, ['subject' => $w->employee, 'evaluator' => $w->itManager, 'colleague' => $w->colleague, 'gmManager' => $w->gmManager], (string) $w->gmManager->employee_id,
            ['scores' => ['evaluator'], 'submit' => ['evaluator'], 'exclude' => ['evaluator'], 'reassign' => ['hr']], ['acknowledge' => ['subject'], 'reassign' => ['evaluator'], 'reopen' => ['hr']]),
        $eScenario('submitted', $eSubmitted->id, ['subject' => $w->colleague, 'evaluator' => $w->itManager, 'colleague' => $w->employee], (string) $w->gmManager->employee_id,
            ['acknowledge' => ['subject'], 'comment' => ['subject'], 'reopen' => ['hr']], ['submit' => ['evaluator'], 'acknowledge' => ['evaluator'], 'reopen' => ['evaluator']]),
        $eScenario('acknowledged + commented', $eCommented->id, ['subject' => $w->itManager, 'evaluator' => $w->gmManager, 'employee' => $w->employee], (string) $w->hr->employee_id,
            ['hr_response' => ['hr']], ['reopen' => ['hr'], 'comment' => ['subject'], 'hr_response' => ['subject']]),
        $eScenario('excluded', $eExcluded->id, ['subject' => $w->hrStaff, 'evaluator' => $w->hr], (string) $w->admin->employee_id,
            ['reopen' => ['admin']], ['exclude' => ['evaluator'], 'acknowledge' => ['subject']]),
        $cScenario('published, requires acknowledgment', $cLive, ['acknowledge' => ['recipient'], 'withdraw' => ['itManager (author)', 'hr'], 'view_recipients' => ['itManager (author)', 'hr']],
            ['view_recipients' => ['recipient'], 'withdraw' => ['recipient', 'opsWorker'], 'acknowledge' => ['opsWorker']]),
        $cScenario('withdrawn', $cWithdrawn, [], ['acknowledge' => ['recipient'], 'withdraw' => ['itManager (author)']]),
        $mScenario('pending', $mPending, ['withdraw' => ['employee']], ['withdraw' => ['hr', 'itManager']]),
        $mScenario('converted to an issue', $mConverted, [], ['withdraw' => ['employee']]),
        $iScenario('open', $iOpen, ['status' => ['hr', 'admin']], ['status' => ['itManager', 'employee', 'deputy']]),
        $iScenario('resolved', $iResolved, [], ['status' => ['hr']]),
    ], 200);
});

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
it('F3: users and password-reset requests: every flag matches its endpoint', function () {
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $inactive = tap(User::factory()->forEmployee(Employee::factory()->inDepartment($w->it)->create())->inactive()->create())->assignRole('employee')->refresh();

    $uActions = fn (array $roles) => [
        ['POST', 'activate', fn () => []],
        ['POST', 'deactivate', fn () => []],
        ['POST', 'temporary-password', fn () => []],
        ['PUT', 'roles', fn () => ['roles' => $roles]],
    ];
    $uScenario = fn (string $state, User $target, array $roles, array $actors, array $ok, array $no) => [
        'family' => 'users', 'state' => $state, 'base' => "/api/v1/users/{$target->id}", 'show' => "/api/v1/users/{$target->id}",
        'list' => ['/api/v1/users?per_page=100', $target->id], 'actions' => $uActions($roles), 'actors' => $actors, 'ok' => $ok, 'no' => $no,
    ];
    $all = ['hr' => $w->hr, 'admin' => $w->admin, 'sysadmin' => $w->sysadmin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'itManager' => $w->itManager];

    // Two password-reset requests about accounts without an email (made the real way, by HR).
    $noEmail = function (string $number) use ($w): User {
        $emp = Employee::factory()->inDepartment($w->it)->create(['email' => null, 'employee_number' => $number]);

        return tap(User::factory()->forEmployee($emp)->create(['last_login_at' => now()->subDay()]))->assignRole('employee')->refresh();
    };
    $victim = $noEmail('NOMAIL-1');
    $prPending = f3Do($this, $w->hr, 'POST', "/api/v1/users/{$victim->id}/temporary-password")->json('data.id');
    $victim2 = $noEmail('NOMAIL-2');
    $prCancelled = f3Do($this, $w->hr, 'POST', "/api/v1/users/{$victim2->id}/temporary-password")->json('data.id');
    f3Do($this, $w->hr, 'POST', "/api/v1/password-reset-requests/{$prCancelled}/cancel");
    $prScenario = fn (string $state, string $id, User $account, array $ok, array $no) => [
        'family' => 'password_reset_requests', 'state' => $state, 'base' => "/api/v1/password-reset-requests/{$id}",
        'list' => ['/api/v1/password-reset-requests?per_page=100', $id],
        'actions' => [['POST', 'approve', fn () => []], ['POST', 'reject', fn () => ['note' => 'Ask in person']], ['POST', 'cancel', fn () => []]],
        'actors' => ['hr (requester)' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin, 'account' => $account],
        'ok' => $ok, 'no' => $no,
    ];

    f3Assert($this, 'identity', [
        $uScenario('ordinary account, active', $w->employee, ['employee', 'storekeeper'], $all + ['self' => $w->employee],
            ['activate' => ['hr', 'ceo'], 'deactivate' => ['hr', 'admin', 'ceo'], 'temporary_password' => ['hr', 'ceo'], 'roles' => ['hr', 'ceo', 'sysadmin']],
            ['deactivate' => ['self', 'sysadmin', 'itManager'], 'roles' => ['self', 'itManager', 'deputy']]),
        $uScenario('ordinary account, inactive', $inactive, ['employee', 'storekeeper'], $all, ['activate' => ['admin']], ['activate' => ['sysadmin', 'itManager']]),
        $uScenario('second HR member (sensitive)', $w->admin, ['employee'], $all + ['self' => $w->admin],
            ['deactivate' => ['ceo', 'deputy', 'sysadmin'], 'roles' => ['ceo', 'sysadmin']], ['deactivate' => ['hr', 'self'], 'roles' => ['hr', 'self']]),
        $prScenario('pending', $prPending, $victim, ['approve' => ['ceo', 'deputy'], 'reject' => ['ceo'], 'cancel' => ['hr (requester)']], ['approve' => ['hr (requester)', 'admin', 'account'], 'cancel' => ['ceo']]),
        $prScenario('cancelled', $prCancelled, $victim2, [], ['approve' => ['ceo'], 'cancel' => ['hr (requester)']]),
    ], 100);
});

// ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
it('F3: complaints: every flag matches its endpoint, for every viewer role (complainant, handler, disclosed)', function () {
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();

    $actions = fn (Complaint $c, string $raiseTo, User $assignee, string $discloseTo) => [
        ['POST', 'raise', fn () => ['level' => $raiseTo]],
        ['POST', 'forward', fn () => []],
        ['POST', 'take', fn () => []],
        ['POST', 'assign', fn () => ['user_id' => $assignee->id]],
        ['POST', 'close', fn () => ['closing_note' => 'Solved']],
        ['POST', 'disclose', fn () => ['disclose_to' => [$discloseTo]]],
        ['POST', 'messages', fn () => ['body' => 'Hello']],
        ['POST', 'attachments', fn () => ['file' => f3Pdf('evidence.pdf')]],
        ['GET', 'messages'],
        ['GET', 'attachments'],
        ['GET', 'access-log'],
    ];
    $everyone = ['complainant' => $w->employee, 'accused colleague' => $w->colleague, 'itManager' => $w->itManager, 'gmManager' => $w->gmManager,
        'hr' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy, 'sysadmin' => $w->sysadmin];
    $scenario = fn (string $state, Complaint $c, string $raiseTo, User $assignee, array $ok, array $no) => [
        'family' => 'complaints', 'state' => $state, 'base' => "/api/v1/complaints/{$c->id}", 'show' => "/api/v1/complaints/{$c->id}",
        'list' => ['/api/v1/complaints?per_page=100', $c->id], 'actions' => $actions($c, $raiseTo, $assignee, (string) $w->colleague->employee_id),
        'actors' => $everyone, 'ok' => $ok, 'no' => $no,
    ];

    $dmOpen = CoreWorld::file($w->employee, [$w->colleague]);
    $hrTaken = CoreWorld::file($w->employee, [$w->colleague]);
    app(ForwardComplaint::class)->handle($hrTaken, $w->itManager);
    app(TakeComplaint::class)->handle($hrTaken->refresh(), $w->hr);
    $closed = CoreWorld::file($w->employee, [$w->colleague]);
    app(CloseComplaint::class)->handle($closed, $w->itManager, 'Solved');
    $disclosed = CoreWorld::file($w->employee, [$w->colleague]);
    app(CloseComplaint::class)->handle($disclosed, $w->itManager, 'Solved');
    app(DiscloseComplaint::class)->handle($disclosed->refresh(), $w->itManager, [(string) $w->colleague->employee_id]);
    $ceoChannel = CoreWorld::file($w->employee, [$w->hrStaff]); // very_confidential → CEO

    f3Assert($this, 'complaints', [
        $scenario('normal, department_manager channel, open', $dmOpen->refresh(), 'confidential', $w->itManager,
            ['raise' => ['complainant', 'itManager'], 'forward' => ['itManager'], 'take' => ['itManager'], 'assign' => ['itManager'], 'close' => ['itManager'],
                'messages' => ['complainant', 'itManager'], 'view_messages' => ['complainant', 'itManager'], 'view_access_log' => ['itManager']],
            ['forward' => ['complainant'], 'take' => ['complainant', 'hr', 'ceo'], 'close' => ['complainant'], 'view_access_log' => ['complainant'], 'disclose' => ['itManager']]),
        $scenario('forwarded to HR, in progress (hr)', $hrTaken->refresh(), 'confidential', $w->admin,
            ['assign' => ['hr'], 'close' => ['hr'], 'take' => ['admin'], 'messages' => ['complainant']],
            ['forward' => ['hr'], 'take' => ['itManager'], 'view_access_log' => ['complainant', 'itManager']]),
        $scenario('closed (not disclosed)', $closed->refresh(), 'confidential', $w->itManager,
            ['disclose' => ['itManager'], 'view_messages' => ['complainant']], ['close' => ['itManager'], 'take' => ['itManager'], 'messages' => ['complainant'], 'raise' => ['complainant']]),
        $scenario('closed and disclosed to the accused colleague', $disclosed->refresh(), 'confidential', $w->itManager,
            [], ['messages' => ['accused colleague'], 'view_messages' => ['accused colleague'], 'view_access_log' => ['accused colleague']]),
        $scenario('very confidential, CEO channel, open', $ceoChannel->refresh(), 'ceo_accused', $w->ceo,
            ['take' => ['ceo'], 'close' => ['ceo']], ['forward' => ['ceo'], 'take' => ['hr', 'admin', 'itManager']]),
    ], 200);
});
