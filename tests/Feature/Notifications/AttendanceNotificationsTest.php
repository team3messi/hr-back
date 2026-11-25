<?php

declare(strict_types=1);

use Illuminate\Notifications\DatabaseNotification;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Calendar\Models\Holiday;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

require_once __DIR__.'/../Attendance/CorrectionHelpers.php';

beforeEach(function () {
    $this->w = attendanceCorrectionWorld(); // today: Tue 2026-11-24 18:00
    $this->w->employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
    DatabaseNotification::query()->delete(); // ignore anything the fixture produced
});

/** @return list<array<string, mixed>> */
function attendanceInboxOf(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
}

it('tells the employee and their current manager about an unexcused absence (T2)', function () {
    $this->w->employee->update(['locale' => 'en']);

    event(new EmployeeAbsent($this->w->employee->employee_id, '2026-11-23'));

    expect(attendanceInboxOf($this->w->employee))->toHaveCount(1)
        ->and(attendanceInboxOf($this->w->employee)[0])->toMatchArray([
            'kind' => 'attendance_absent',
            'body' => 'You were recorded absent (unexcused) on 2026-11-23. If this is wrong, submit leave or a fingerprint correction.',
            'url_path' => "/attendance/{$this->w->employee->employee_id}?date=2026-11-23",
        ])
        ->and(attendanceInboxOf($this->w->manager)[0]['body'])->toBe('سُجّل سارة علي غائباً (بدون عذر) بتاريخ 2026-11-23.')
        ->and(attendanceInboxOf($this->w->topManager))->toBe([])
        ->and(attendanceInboxOf($this->w->hr))->toBe([]);
});

it('tells the employee about an incomplete day with the correction deadline (T4)', function () {
    event(new DayIncomplete($this->w->employee->employee_id, '2026-11-23'));

    // Mon 23 + 3 working days (Fri is the weekend): Tue 24, Wed 25, Thu 26.
    expect(attendanceInboxOf($this->w->employee))->toHaveCount(1)
        ->and(attendanceInboxOf($this->w->employee)[0]['body'])->toBe('يوجد في دوامك بتاريخ 2026-11-23 بصمة واحدة فقط. قدّم طلب تصحيح بصمة قبل 2026-11-26.')
        ->and(attendanceInboxOf($this->w->manager))->toBe([]);
});

it('warns the manager and active hr users when the monthly lateness passes the threshold (T3)', function () {
    $this->w->manager->update(['locale' => 'en']);
    $inactiveHr = tap(userWithRoleList(Role::Hr))->update(['is_active' => false]);

    event(new LatenessThresholdExceeded($this->w->employee->employee_id, 2026, 11, 75));

    expect(attendanceInboxOf($this->w->manager)[0])->toMatchArray([
        'kind' => 'attendance_lateness',
        'body' => 'Late arrival and early leave of Sara Ali reached 75 minutes in 2026-11 (threshold: 60 minutes).',
        'url_path' => "/attendance/{$this->w->employee->employee_id}?date=2026-11-01",
    ])
        ->and(array_column(attendanceInboxOf($this->w->hr), 'kind'))->toBe(['attendance_lateness'])
        ->and(attendanceInboxOf($inactiveHr))->toBe([])
        ->and(attendanceInboxOf($this->w->employee))->toBe([]);
});

it('skips an unusable manager (inactive account) and tells the next manager up', function () {
    $this->w->manager->update(['is_active' => false]);

    event(new EmployeeAbsent($this->w->employee->employee_id, '2026-11-23'));

    expect(array_column(attendanceInboxOf($this->w->topManager), 'kind'))->toBe(['attendance_absent']);
});

it('never sends the lateness warning to the late employee, even when they are in HR', function () {
    $otherHr = moveUserToDepartment(userWithRoleList(Role::Hr), $this->w->ops);

    event(new LatenessThresholdExceeded($this->w->hr->employee_id, 2026, 11, 90));

    expect(attendanceInboxOf($this->w->hr))->toBe([])
        ->and(array_column(attendanceInboxOf($otherHr), 'kind'))->toBe(['attendance_lateness']);
});

it('sends the incomplete-day message without a deadline when none can be computed', function () {
    Holiday::factory()->create(['starts_on' => '2026-11-24', 'ends_on' => '2037-01-01']);

    event(new DayIncomplete($this->w->employee->employee_id, '2026-11-23'));

    expect(attendanceInboxOf($this->w->employee)[0]['body'])->toBe('يوجد في دوامك بتاريخ 2026-11-23 بصمة واحدة فقط. راجع الموارد البشرية لتصحيحها.');
});

it('sends a manager\'s own absence to the next manager up', function () {
    event(new EmployeeAbsent($this->w->manager->employee_id, '2026-11-23'));

    expect(array_column(attendanceInboxOf($this->w->topManager), 'kind'))->toBe(['attendance_absent']);
});

it('names the fingerprint correction in the approval notifications and links to it', function () {
    $this->w->employee->update(['locale' => 'en']);
    $id = submitCorrection($this->w->employee)->assertCreated()->json('data.id');
    $correction = FingerprintCorrection::query()->findOrFail($id);

    expect(collect(attendanceInboxOf($this->w->manager))->last())->toMatchArray([
        'kind' => 'approval.step_activated',
        'subject_type' => 'fingerprint_correction',
        'url_path' => "/requests/fingerprint_correction/{$id}",
    ])
        ->and(collect(attendanceInboxOf($this->w->manager))->last()['body'])->toContain('تصحيح البصمة');

    foreach ([$this->w->manager, $this->w->hr] as $approver) {
        actingAsUser($approver);
        $step = $correction->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/approval-steps/{$step->id}/approve")->assertOk();
    }

    expect(collect(attendanceInboxOf($this->w->employee))->last())->toMatchArray([
        'kind' => 'approval.approved',
        'body' => 'The fingerprint correction request of Sara Ali was approved.',
    ]);
});
