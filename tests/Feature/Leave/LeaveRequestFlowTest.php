<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Identity\Enums\Role;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\StepStatus;

require_once __DIR__.'/Support/helpers.php';

// Thursday 19 November 2026 (Friday is the weekend).
beforeEach(function () {
    lvSetup();
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
});

function lvSubmit(array $payload, string $code = 'annual'): TestResponse
{
    return test()->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType($code)->id, ...$payload]);
}

describe('POST leave-requests', function () {
    it('submits own leave: pending, days reserved, approval started at the department manager', function () {
        Sanctum::actingAs($this->team['user']);

        $id = lvSubmit(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-24', 'reason' => 'Family'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount', 3)
            ->assertJsonPath('data.awaiting', 'Awaiting department manager')
            ->assertJsonPath('data.recorded_by_hr', false)
            ->json('data.id');

        $request = LeaveRequest::query()->findOrFail($id);
        expect($request->days()->where('is_active', true)->count())->toBe(3)
            ->and($request->approvalInstance?->status)->toBe(InstanceStatus::Pending)
            ->and($request->approvalInstance?->currentStep()?->assigned_employee_id)->toBe($this->team['manager']->id)
            ->and(lvAvailable($this->team['employee'], 'annual', '2026-11-22'))->toBe(16.25);
    });

    it('is approved by the manager then HR, and the days stay consumed', function () {
        Sanctum::actingAs($this->team['user']);
        $request = LeaveRequest::query()->findOrFail(lvSubmit(['starts_on' => '2026-11-22'])->json('data.id'));

        lvApprove($request, $this->team['managerUser']);
        expect($request->fresh()?->status)->toBe(LeaveRequestStatus::Pending);
        lvApprove($request, $this->team['hr']);

        expect($request->fresh()?->status)->toBe(LeaveRequestStatus::Approved)
            ->and(lvAvailable($this->team['employee'], 'annual', '2026-11-22'))->toBe(18.25);
    });

    it('gives the days back when rejected', function () {
        Sanctum::actingAs($this->team['user']);
        $request = LeaveRequest::query()->findOrFail(lvSubmit(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-24'])->json('data.id'));

        lvReject($request, $this->team['managerUser']);

        expect($request->fresh()?->status)->toBe(LeaveRequestStatus::Rejected)
            ->and($request->days()->where('is_active', true)->count())->toBe(0)
            ->and(lvAvailable($this->team['employee'], 'annual', '2026-11-22'))->toBe(19.25);
    });

    it('refuses an insufficient balance and writes nothing (R13)', function () {
        Sanctum::actingAs($this->team['user']);

        lvSubmit(['starts_on' => '2026-12-30', 'ends_on' => '2027-01-03'])->assertUnprocessable()->assertJsonValidationErrors('balance');
        expect(LeaveRequest::query()->count())->toBe(0);
    });

    it('cannot double-spend: a second request sees the first one reserved', function () {
        EmployeeLeaveEntitlement::query()->create([
            'employee_id' => $this->team['employee']->id, 'leave_type_id' => lvType('annual')->id, 'amount' => 3.6, 'effective_from' => '2020-01-01',
        ]); // 0.3 / month → 3.30 by November
        Sanctum::actingAs($this->team['user']);

        lvSubmit(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-23'])->assertCreated();
        lvSubmit(['starts_on' => '2026-11-24', 'ends_on' => '2026-11-25'])->assertUnprocessable()->assertJsonValidationErrors('balance');
        lvSubmit(['starts_on' => '2026-11-24'])->assertCreated();
    });

    it('serializes submissions per employee with the leave lock', function () {
        $employeeId = $this->team['employee']->id;
        config(['database.connections.lock_holder' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('lock_holder');
        $other->select('SELECT pg_advisory_lock(hashtext(?))', ['leave:'.$employeeId]);
        Sanctum::actingAs($this->team['user']);

        try {
            DB::statement("SET lock_timeout = '300ms'");
            $response = lvSubmit(['starts_on' => '2026-11-22']);
        } finally {
            DB::statement('SET lock_timeout = 0');
            $other->select('SELECT pg_advisory_unlock(hashtext(?))', ['leave:'.$employeeId]);
            $other->disconnect();
        }

        // Blocked behind the other session's lock on this employee's leave (lock timeout → server error).
        $response->assertStatus(500);
    })->skip(fn () => config('database.default') !== 'pgsql', 'PostgreSQL only');

    it('lets a manager submit on behalf: the manager step is skipped (D4)', function () {
        Sanctum::actingAs($this->team['managerUser']);

        $id = lvSubmit(['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-22'])
            ->assertCreated()->assertJsonPath('data.awaiting', 'Awaiting HR')->json('data.id');

        $steps = LeaveRequest::query()->findOrFail($id)->approvalInstance?->steps;
        expect($steps?->first()?->status)->toBe(StepStatus::Skipped)
            ->and(LeaveRequest::query()->findOrFail($id)->submitted_by_user_id)->toBe($this->team['managerUser']->id);
    });

    it('lets HR record leave: approved at once, no chain, any date, audited, notified (owner decision)', function () {
        Event::fake([LeaveRecorded::class]);
        Sanctum::actingAs($this->team['hr']);

        $id = lvSubmit(['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-11'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.recorded_by_hr', true)
            ->assertJsonPath('data.approval', null)
            ->json('data.id');

        expect(LeaveRequest::query()->findOrFail($id)->approvalInstance)->toBeNull()
            ->and(AuditLog::query()->where('action', AuditAction::LeaveRecorded)->where('subject_id', $id)->exists())->toBeTrue()
            ->and(lvAvailable($this->team['employee'], 'annual'))->toBe(17.25);
        Event::assertDispatched(LeaveRecorded::class, fn (LeaveRecorded $e): bool => $e->leaveRequestId === $id);
    });

    it('still applies eligibility and the balance to HR recording', function () {
        $trainee = lvEmployee(type: EmploymentType::trainee());
        Sanctum::actingAs($this->team['hr']);

        lvSubmit(['employee_id' => $trainee->id, 'starts_on' => '2026-11-10'])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
        lvSubmit(['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-01', 'ends_on' => '2026-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('balance');
    });

    it('forbids submitting for someone outside one\'s team', function () {
        Sanctum::actingAs(userWithRoles([Role::DeputyCeo]));
        lvSubmit(['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-22'])->assertForbidden();

        Sanctum::actingAs(userWithRoles());
        lvSubmit(['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-22'])->assertForbidden();
    });

    it('requires the maternity document at submission, stored as restricted', function () {
        $woman = lvEmployee(['department_id' => $this->team['department']->id, 'gender' => Gender::Female]);
        Sanctum::actingAs(userWithRoles(employee: $woman));

        lvSubmit(['starts_on' => '2026-11-25'], 'maternity')->assertUnprocessable()->assertJsonValidationErrors('attachments');

        $response = $this->post('/api/v1/leave-requests', [
            'leave_type_id' => lvType('maternity')->id, 'starts_on' => '2026-11-25',
            'attachments' => [UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertCreated();

        expect($response->json('data.amount'))->toBe(98)
            ->and($response->json('data.attachments.0.restricted'))->toBeTrue()
            ->and($response->json('data.has_attachment'))->toBeTrue();
    });

    it('rejects an overlapping request', function () {
        Sanctum::actingAs($this->team['user']);
        lvSubmit(['starts_on' => '2026-11-22'])->assertCreated();

        lvSubmit(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-23'])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    });
});

describe('withdraw, cancel and shorten', function () {
    it('lets the employee withdraw a pending request (days given back)', function () {
        Sanctum::actingAs($this->team['user']);
        $id = lvSubmit(['starts_on' => '2026-11-22'])->json('data.id');

        $this->postJson("/api/v1/leave-requests/{$id}/withdraw", ['reason' => 'Changed plans'])->assertOk()->assertJsonPath('data.status', 'cancelled');

        expect(LeaveRequestDay::query()->where('leave_request_id', $id)->where('is_active', true)->exists())->toBeFalse()
            ->and(LeaveRequest::query()->findOrFail($id)->approvalInstance?->status)->toBe(InstanceStatus::Cancelled);
        $this->postJson("/api/v1/leave-requests/{$id}/withdraw")->assertUnprocessable();
    });

    it('forbids others to withdraw, and refuses withdrawing approved leave', function () {
        Sanctum::actingAs($this->team['user']);
        $request = LeaveRequest::query()->findOrFail(lvSubmit(['starts_on' => '2026-11-22'])->json('data.id'));

        Sanctum::actingAs($this->team['hr']);
        $this->postJson("/api/v1/leave-requests/{$request->id}/withdraw")->assertForbidden();

        lvApprove($request, $this->team['managerUser']);
        lvApprove($request, $this->team['hr']);
        Sanctum::actingAs($this->team['user']);
        $this->postJson("/api/v1/leave-requests/{$request->id}/withdraw")->assertUnprocessable();
    });

    it('lets the employee cancel approved leave before its first day; HR is notified (R16)', function () {
        Event::fake([LeaveCancelled::class]);
        Sanctum::actingAs($this->team['user']);
        $request = LeaveRequest::query()->findOrFail(lvSubmit(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-23'])->json('data.id'));
        lvApprove($request, $this->team['managerUser']);
        lvApprove($request, $this->team['hr']);

        Sanctum::actingAs($this->team['managerUser']);
        $this->postJson("/api/v1/leave-requests/{$request->id}/cancel")->assertForbidden();

        Sanctum::actingAs($this->team['user']);
        $this->postJson("/api/v1/leave-requests/{$request->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        expect(lvAvailable($this->team['employee'], 'annual'))->toBe(19.25);
        Event::assertDispatched(LeaveCancelled::class, fn (LeaveCancelled $e): bool => $e->leaveRequestId === $request->id && $e->cancelledByUserId === $this->team['user']->id);
    });

    it('refuses cancelling once the leave has started, and pending requests', function () {
        $started = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-19']);
        $pending = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-25'], LeaveRequestStatus::Pending);
        Sanctum::actingAs($this->team['hr']);

        $this->postJson("/api/v1/leave-requests/{$started->id}/cancel")->assertUnprocessable();
        $this->postJson("/api/v1/leave-requests/{$pending->id}/cancel")->assertUnprocessable();
    });

    it('lets HR cancel recorded leave before it starts', function () {
        Sanctum::actingAs($this->team['hr']);
        $id = lvSubmit(['employee_id' => $this->team['employee']->id, 'starts_on' => '2026-11-22'])->json('data.id');

        $this->postJson("/api/v1/leave-requests/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        expect(lvAvailable($this->team['employee'], 'annual'))->toBe(19.25);
    });

    it('lets HR shorten approved leave, past dates included: days refunded, timeline and audit (E11)', function () {
        Sanctum::actingAs($this->team['user']);
        $request = LeaveRequest::query()->findOrFail(lvSubmit(['starts_on' => '2026-11-22', 'ends_on' => '2026-11-26'])->json('data.id'));
        lvApprove($request, $this->team['managerUser']);
        lvApprove($request, $this->team['hr']);

        $this->postJson("/api/v1/leave-requests/{$request->id}/shorten", ['ends_on' => '2026-11-23'])->assertForbidden();

        Sanctum::actingAs($this->team['hr']);
        $this->postJson("/api/v1/leave-requests/{$request->id}/shorten", ['ends_on' => '2026-11-21'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->postJson("/api/v1/leave-requests/{$request->id}/shorten", ['ends_on' => '2026-11-26'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');

        $this->postJson("/api/v1/leave-requests/{$request->id}/shorten", ['ends_on' => '2026-11-23'])
            ->assertOk()
            ->assertJsonPath('data.ends_on', '2026-11-23')
            ->assertJsonPath('data.original_ends_on', '2026-11-26')
            ->assertJsonPath('data.amount', 2)
            ->assertJsonPath('data.status', 'approved');

        $event = $request->approvalInstance()->firstOrFail()->events()->where('type', ApprovalEventType::Shortened)->sole();
        expect($event->meta)->toMatchArray(['old_end' => '2026-11-26', 'new_end' => '2026-11-23', 'refunded' => 3])
            ->and(AuditLog::query()->where('action', AuditAction::LeaveShortened)->exists())->toBeTrue()
            ->and(lvAvailable($this->team['employee'], 'annual'))->toBe(17.25);
    });
});

describe('reading requests', function () {
    it('shows the request with steps and timeline to whoever may see it', function () {
        Sanctum::actingAs($this->team['user']);
        $id = lvSubmit(['starts_on' => '2026-11-22', 'reason' => 'Trip'])->json('data.id');

        foreach ([$this->team['user'], $this->team['managerUser'], $this->team['hr'], userWithRoles([Role::Hr])] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson("/api/v1/leave-requests/{$id}")
                ->assertOk()
                ->assertJsonPath('data.reason', 'Trip')
                ->assertJsonPath('data.approval.status', 'pending')
                ->assertJsonCount(2, 'data.approval.steps')
                ->assertJsonPath('data.days.0.date', '2026-11-22');
        }

        Sanctum::actingAs(userWithRoles());
        $this->getJson("/api/v1/leave-requests/{$id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
    });

    it('lists by visibility with filters', function () {
        $mine = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-22']);
        $outsider = lvRequest(lvEmployee(), lvType('sick'), ['2026-10-05'], LeaveRequestStatus::Pending);

        $ids = fn (string $url = '/api/v1/leave-requests'): array => collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        Sanctum::actingAs($this->team['user']);
        expect($ids())->toBe([$mine->id]);

        Sanctum::actingAs($this->team['managerUser']);
        expect($ids())->toBe([$mine->id]);

        Sanctum::actingAs(userWithRoles([Role::Hr]));
        expect($ids())->toHaveCount(2)
            ->and($ids('/api/v1/leave-requests?status=pending'))->toBe([$outsider->id])
            ->and($ids('/api/v1/leave-requests?from=2026-11-01&to=2026-11-30'))->toBe([$mine->id])
            ->and($ids("/api/v1/leave-requests?department_id={$this->team['department']->id}"))->toBe([$mine->id])
            ->and($ids('/api/v1/leave-requests?leave_type_id='.lvType('sick')->id))->toBe([$outsider->id]);

        $this->getJson('/api/v1/leave-requests?status=x&from=bad')->assertUnprocessable()->assertJsonValidationErrors(['status', 'from']);
    });
});
