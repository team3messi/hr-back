<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Organization\Models\Department;

require_once __DIR__.'/CorrectionHelpers.php';

beforeEach(function () {
    $this->w = attendanceCorrectionWorld(); // today: Tue 2026-11-24 18:00
});

function decideCorrection(User $as, FingerprintCorrection $correction, string $action = 'approve', array $body = []): void
{
    actingAsUser($as);
    $step = $correction->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
    test()->postJson("/api/v1/approval-steps/{$step->id}/{$action}", $body)->assertOk();
}

describe('POST attendance/corrections', function () {
    it('submits my correction into its chain: department manager, then HR', function () {
        submitCorrection($this->w->employee, [])->assertCreated()
            ->assertJsonPath('data.date', '2026-11-23')
            ->assertJsonPath('data.requested_in', '08:00')
            ->assertJsonPath('data.requested_out', '16:00')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.employee.id', $this->w->employee->employee_id)
            ->assertJsonPath('data.submitted_by.id', $this->w->employee->id)
            ->assertJsonPath('data.approval.request_type', 'fingerprint_correction')
            ->assertJsonPath('data.approval.steps.0.assigned_employee.id', $this->w->manager->employee_id)
            ->assertJsonPath('data.approval.steps.1.status', 'waiting');
    });

    it('accepts only a check-in or only a check-out, and the date itself', function () {
        submitCorrection($this->w->employee, ['requested_out' => null])->assertCreated();
        submitCorrection($this->w->employee, ['date' => '2026-11-24', 'requested_in' => null, 'requested_out' => '16:00'])->assertCreated();
    });

    it('lets a manager submit on behalf of an employee in the subtree: the manager step is skipped', function () {
        submitCorrection($this->w->topManager, ['employee_id' => $this->w->employee->employee_id])->assertCreated()
            ->assertJsonPath('data.submitted_by.id', $this->w->topManager->id)
            ->assertJsonPath('data.approval.steps.0.status', 'skipped')
            ->assertJsonPath('data.approval.steps.1.status', 'pending');
    });

    it('refuses (403, before validation) on-behalf submissions without manager rights, and unknown ids', function (string $case) {
        [$as, $employeeId] = match ($case) {
            'colleague' => [$this->w->colleague, $this->w->employee->employee_id],
            'hr' => [$this->w->hr, $this->w->employee->employee_id],
            'other manager' => [managerUserOf(Department::factory()->create()), $this->w->employee->employee_id],
            'unknown id' => [$this->w->manager, '0195f3b0-0000-7000-8000-000000000000'],
            'malformed id' => [$this->w->manager, 'abc'],
        };

        submitCorrection($as, ['employee_id' => $employeeId, 'reason' => ''])->assertForbidden();
        expect(FingerprintCorrection::query()->count())->toBe(0);
    })->with(['colleague', 'hr', 'other manager', 'unknown id', 'malformed id']);

    it('refuses an account without an employee record', function () {
        submitCorrection(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value))->assertForbidden();
    });

    it('validates the business rules (T7, A5)', function (array $payload, string $error) {
        submitCorrection($this->w->employee, $payload)->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing reason' => [['reason' => ''], 'reason'],
        'neither in nor out' => [['requested_in' => null, 'requested_out' => null], 'requested_in'],
        'bad time' => [['requested_in' => '8am'], 'requested_in'],
        'future date' => [['date' => '2026-11-25'], 'date'],
        'window passed (Thu 19 → deadline Mon 23)' => [['date' => '2026-11-19'], 'date'],
        'weekend (Friday)' => [['date' => '2026-11-20'], 'date'],
        'out before in' => [['requested_in' => '16:00', 'requested_out' => '08:00'], 'requested_out'],
        'next day without a night shift' => [['requested_out_next_day' => true], 'requested_out_next_day'],
        'far outside the shift' => [['requested_in' => '02:00'], 'requested_in'],
        'time still in the future (today 20:00)' => [['date' => '2026-11-24', 'requested_in' => null, 'requested_out' => '20:00'], 'requested_out'],
    ]);

    it('accepts the last day of the window (Sat 21 → deadline Tue 24)', function () {
        submitCorrection($this->w->employee, ['date' => '2026-11-21'])->assertCreated();
    });

    it('allows one pending or approved correction per day; a withdrawn one frees the day', function () {
        $id = submitCorrection($this->w->employee)->assertCreated()->json('data.id');
        submitCorrection($this->w->employee, ['requested_in' => '08:05'])->assertUnprocessable()->assertJsonValidationErrors('date');

        test()->postJson("/api/v1/attendance/corrections/{$id}/withdraw")->assertOk();
        submitCorrection($this->w->employee, ['requested_in' => '08:05'])->assertCreated();
    });

    it('refuses a time covered by approved leave (full day, hours)', function () {
        approvedLeaveOn($this->w->employee, '2026-11-23');
        submitCorrection($this->w->employee)->assertUnprocessable()->assertJsonValidationErrors('date');

        approvedLeaveOn($this->w->manager, '2026-11-22', DayPart::Hours, '14:00', '16:00');
        submitCorrection($this->w->manager, ['date' => '2026-11-22', 'requested_in' => null, 'requested_out' => '15:00'])->assertUnprocessable()->assertJsonValidationErrors('date');
        submitCorrection($this->w->manager, ['date' => '2026-11-22', 'requested_in' => '08:00', 'requested_out' => null])->assertCreated();
    });

    it('treats a window it cannot compute (no working day for years) as closed', function () {
        Holiday::factory()->create(['starts_on' => '2026-11-24', 'ends_on' => '2037-01-01']);

        submitCorrection($this->w->employee)->assertUnprocessable()->assertJsonValidationErrors('date');
    });

    it('refuses (422) a terminated employee, even on behalf', function () {
        $this->w->employee->employee->update(['status' => 'terminated', 'terminated_at' => '2026-11-24']);

        submitCorrection($this->w->manager, ['employee_id' => $this->w->employee->employee_id])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    });

    it('accepts a next-day check-out for a night shift', function () {
        ScheduleAssignment::factory()->forEmployee($this->w->employee->employee)->create([
            'work_schedule_id' => WorkSchedule::factory()->withHours('22:00', '06:00', [6, 0, 1, 2, 3, 4], crossesMidnight: true)->create()->id,
        ]);

        submitCorrection($this->w->employee, ['date' => '2026-11-22', 'requested_in' => '22:00', 'requested_out' => '06:00', 'requested_out_next_day' => true])
            ->assertCreated()->assertJsonPath('data.requested_out_next_day', true);
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/attendance/corrections', [])->assertUnauthorized();
    });
});

describe('approval', function () {
    it('on final approval adds the corrected punches, voids the ones they supersede and recalculates the day', function () {
        $wrongIn = makePunch($this->w->employee, '2026-11-23 06:30:00');   // before the requested check-in: superseded
        $kept = makePunch($this->w->employee, '2026-11-23 12:00:00');      // between: kept
        $wrongOut = makePunch($this->w->employee, '2026-11-23 20:00:00');  // after the requested check-out: superseded
        $otherDay = makePunch($this->w->employee, '2026-11-22 06:00:00');  // another day: untouched
        $correction = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee)->json('data.id'));
        Event::fake([PunchesRecorded::class]);

        decideCorrection($this->w->manager, $correction);
        expect(AttendancePunch::query()->where('source', 'correction')->count())->toBe(0);
        decideCorrection($this->w->hr, $correction);

        $added = AttendancePunch::query()->where('fingerprint_correction_id', $correction->id)->orderBy('punched_at')->get();
        expect($correction->refresh()->status->value)->toBe('approved')
            ->and($added->map(fn ($p) => $p->punched_at->format('Y-m-d H:i'))->all())->toBe(['2026-11-23 08:00', '2026-11-23 16:00'])
            ->and($added->every(fn ($p) => $p->source->value === 'correction' && $p->reason === 'نسيت البصمة' && $p->created_by_user_id === $this->w->hr->id))->toBeTrue()
            ->and($wrongIn->refresh()->voided_at)->not->toBeNull()
            ->and($wrongIn->void_reason)->toContain($correction->id)
            ->and($wrongIn->voided_by_user_id)->toBe($this->w->hr->id)
            ->and($wrongOut->refresh()->voided_at)->not->toBeNull()
            ->and($kept->refresh()->voided_at)->toBeNull()
            ->and($otherDay->refresh()->voided_at)->toBeNull();

        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $this->w->employee->employee_id && in_array('2026-11-23', $e->dates, true));

        actingAsUser($this->w->employee);
        $this->getJson("/api/v1/attendance/corrections/{$correction->id}")->assertOk()->assertJsonCount(2, 'data.punches')->assertJsonPath('data.punches.0.source', 'correction');
    });

    it('limits a night-shift correction to its own shift: the previous night\'s check-out stays valid', function () {
        ScheduleAssignment::factory()->forEmployee($this->w->employee->employee)->create([
            'work_schedule_id' => WorkSchedule::factory()->withHours('22:00', '06:00', [6, 0, 1, 2, 3, 4], crossesMidnight: true)->create()->id,
        ]);
        $lastNightOut = makePunch($this->w->employee, '2026-11-23 05:55:00'); // Sunday's night shift
        $wrongIn = makePunch($this->w->employee, '2026-11-23 20:30:00');      // Monday's shift, before the corrected check-in
        $correction = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee, [
            'date' => '2026-11-23', 'requested_in' => '22:00', 'requested_out' => null,
        ])->assertCreated()->json('data.id'));

        decideCorrection($this->w->manager, $correction);
        decideCorrection($this->w->hr, $correction);

        expect($lastNightOut->refresh()->voided_at)->toBeNull()
            ->and($wrongIn->refresh()->voided_at)->not->toBeNull()
            ->and(AttendancePunch::query()->where('fingerprint_correction_id', $correction->id)->sole()->punched_at->format('Y-m-d H:i'))->toBe('2026-11-23 22:00');
    });

    it('re-checks approved leave at the final approval (rolled back, still pending)', function () {
        $correction = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee)->json('data.id'));
        decideCorrection($this->w->manager, $correction);
        approvedLeaveOn($this->w->employee, '2026-11-23'); // approved after the submission

        actingAsUser($this->w->hr);
        $step = $correction->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/approval-steps/{$step->id}/approve")->assertUnprocessable()->assertJsonValidationErrors('date');

        expect($correction->refresh()->status->value)->toBe('pending')
            ->and(AttendancePunch::query()->count())->toBe(0);
    });

    it('skips a punch HR voided before the approval and keeps HR\'s reason', function () {
        $punch = makePunch($this->w->employee, '2026-11-23 06:30:00');
        $correction = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee)->json('data.id'));
        decideCorrection($this->w->manager, $correction);
        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/attendance/punches/{$punch->id}/void", ['reason' => 'خطأ'])->assertOk();

        decideCorrection($this->w->hr, $correction);

        expect($correction->refresh()->status->value)->toBe('approved')
            ->and($punch->refresh()->void_reason)->toBe('خطأ');
    });

    it('cancels pending corrections when the employee is terminated (E6), keeping approved ones', function () {
        $approved = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee, ['date' => '2026-11-22'])->json('data.id'));
        decideCorrection($this->w->manager, $approved);
        decideCorrection($this->w->hr, $approved);
        $pending = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee)->json('data.id'));

        actingAsUser($this->w->hr);
        $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/terminate", ['terminated_at' => '2026-11-24', 'termination_reason' => 'استقالة'])->assertOk();

        expect($pending->refresh()->status->value)->toBe('cancelled')
            ->and($pending->approvalInstance()->firstOrFail()->cancel_reason)->toBe(__('attendance_corrections.cancelled_terminated'))
            ->and($approved->refresh()->status->value)->toBe('approved');
    });

    it('adds nothing when rejected', function () {
        $correction = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee)->json('data.id'));

        decideCorrection($this->w->manager, $correction, 'reject', ['reason' => 'لم تحضر']);

        expect($correction->refresh()->status->value)->toBe('rejected')
            ->and(AttendancePunch::query()->count())->toBe(0);
    });
});

describe('POST attendance/corrections/{id}/withdraw', function () {
    it('lets the employee or the submitter withdraw while pending', function () {
        $own = submitCorrection($this->w->employee)->json('data.id');
        $this->postJson("/api/v1/attendance/corrections/{$own}/withdraw")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $onBehalf = submitCorrection($this->w->manager, ['employee_id' => $this->w->colleague->employee_id])->json('data.id');
        $this->postJson("/api/v1/attendance/corrections/{$onBehalf}/withdraw")->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('refuses others (403 when they see it, 404 when it is hidden: A.18) and a decided correction (422)', function () {
        $correction = FingerprintCorrection::query()->findOrFail(submitCorrection($this->w->employee)->json('data.id'));

        foreach ([[$this->w->manager, 403], [$this->w->hr, 403], [$this->w->colleague, 404]] as [$other, $status]) {
            actingAsUser($other);
            $this->postJson("/api/v1/attendance/corrections/{$correction->id}/withdraw")->assertStatus($status);
        }

        decideCorrection($this->w->manager, $correction);
        decideCorrection($this->w->hr, $correction);
        actingAsUser($this->w->employee);
        $this->postJson("/api/v1/attendance/corrections/{$correction->id}/withdraw")->assertUnprocessable()->assertJsonValidationErrors('request');
    });
});

describe('GET attendance/corrections and GET attendance/corrections/{id}', function () {
    it('shows each user what they may see', function () {
        $own = submitCorrection($this->w->employee)->json('data.id');
        $colleagues = submitCorrection($this->w->colleague)->json('data.id');
        $hrs = submitCorrection($this->w->hr)->json('data.id');

        $ids = function (User $as): array {
            actingAsUser($as);

            return collect($this->getJson('/api/v1/attendance/corrections')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        };

        expect($ids($this->w->employee))->toBe([$own])
            ->and($ids($this->w->manager))->toBe(collect([$own, $colleagues])->sort()->values()->all())
            ->and($ids($this->w->hr))->toHaveCount(3)
            ->and($ids($this->w->admin))->toHaveCount(3) // attendance.view_all
            ->and($ids(managerUserOf(Department::factory()->create())))->toBe([])
            ->and($hrs)->toBeString();
    });

    it('filters by status and mine', function () {
        submitCorrection($this->w->employee);
        $withdrawn = submitCorrection($this->w->employee, ['date' => '2026-11-22'])->json('data.id');
        $this->postJson("/api/v1/attendance/corrections/{$withdrawn}/withdraw")->assertOk();
        actingAsUser($this->w->hr);

        $this->getJson('/api/v1/attendance/corrections?status=cancelled')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $withdrawn);
        $this->getJson('/api/v1/attendance/corrections?mine=1')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/attendance/corrections?status=nope')->assertUnprocessable()->assertJsonValidationErrors('status');
    });

    it('shows the detail to the allowed users only', function () {
        $id = submitCorrection($this->w->employee)->json('data.id');

        foreach ([$this->w->employee, $this->w->manager, $this->w->topManager, $this->w->hr, $this->w->admin] as $viewer) {
            actingAsUser($viewer);
            $this->getJson("/api/v1/attendance/corrections/{$id}")->assertOk()->assertJsonStructure(['data' => ['approval' => ['steps', 'timeline']]]);
        }

        actingAsUser($this->w->colleague);
        $this->getJson("/api/v1/attendance/corrections/{$id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/attendance/corrections')->assertUnauthorized();
    });
});
