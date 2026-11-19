<?php

declare(strict_types=1);

use Illuminate\Notifications\DatabaseNotification;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

require_once __DIR__.'/../Attendance/CorrectionHelpers.php';

beforeEach(function () {
    $this->w = w3AttendanceWorld(); // today: Tue 2026-11-24 18:00
    $this->w->employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
    DatabaseNotification::query()->delete(); // ignore anything the fixture produced
});

/** @return list<array<string, mixed>> */
function w3AttInbox(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
}

it('tells the employee and their current manager about an unexcused absence (T2)', function () {
    $this->w->employee->update(['locale' => 'en']);

    event(new EmployeeAbsent($this->w->employee->employee_id, '2026-11-23'));

    expect(w3AttInbox($this->w->employee))->toHaveCount(1)
        ->and(w3AttInbox($this->w->employee)[0])->toMatchArray([
            'kind' => 'attendance_absent',
            'body' => 'You were recorded absent (unexcused) on 2026-11-23. If this is wrong, submit leave or a fingerprint correction.',
            'url_path' => "/attendance/{$this->w->employee->employee_id}?date=2026-11-23",
        ])
        ->and(w3AttInbox($this->w->manager)[0]['body'])->toBe('سُجّل سارة علي غائباً (بدون عذر) بتاريخ 2026-11-23.')
        ->and(w3AttInbox($this->w->topManager))->toBe([])
        ->and(w3AttInbox($this->w->hr))->toBe([]);
});

it('tells the employee about an incomplete day with the correction deadline (T4)', function () {
    event(new DayIncomplete($this->w->employee->employee_id, '2026-11-23'));

    // Mon 23 + 3 working days (Fri is the weekend): Tue 24, Wed 25, Thu 26.
    expect(w3AttInbox($this->w->employee))->toHaveCount(1)
        ->and(w3AttInbox($this->w->employee)[0]['body'])->toBe('يوجد في دوامك بتاريخ 2026-11-23 بصمة واحدة فقط. قدّم طلب تصحيح بصمة قبل 2026-11-26.')
        ->and(w3AttInbox($this->w->manager))->toBe([]);
});

it('warns the manager and active hr users when the monthly lateness passes the threshold (T3)', function () {
    $this->w->manager->update(['locale' => 'en']);
    $inactiveHr = tap(w3User(Role::Hr))->update(['is_active' => false]);

    event(new LatenessThresholdExceeded($this->w->employee->employee_id, 2026, 11, 75));

    expect(w3AttInbox($this->w->manager)[0])->toMatchArray([
        'kind' => 'attendance_lateness',
        'body' => 'Late arrival and early leave of Sara Ali reached 75 minutes in 2026-11 (threshold: 60 minutes).',
        'url_path' => "/attendance/{$this->w->employee->employee_id}?date=2026-11-01",
    ])
        ->and(array_column(w3AttInbox($this->w->hr), 'kind'))->toBe(['attendance_lateness'])
        ->and(w3AttInbox($inactiveHr))->toBe([])
        ->and(w3AttInbox($this->w->employee))->toBe([]);
});

it('sends a manager\'s own absence to the next manager up', function () {
    event(new EmployeeAbsent($this->w->manager->employee_id, '2026-11-23'));

    expect(array_column(w3AttInbox($this->w->topManager), 'kind'))->toBe(['attendance_absent']);
});

it('names the fingerprint correction in the approval notifications and links to it', function () {
    $this->w->employee->update(['locale' => 'en']);
    $id = w3Correct($this->w->employee)->assertCreated()->json('data.id');
    $correction = FingerprintCorrection::query()->findOrFail($id);

    expect(collect(w3AttInbox($this->w->manager))->last())->toMatchArray([
        'kind' => 'approval.step_activated',
        'subject_type' => 'fingerprint_correction',
        'url_path' => "/requests/fingerprint_correction/{$id}",
    ])
        ->and(collect(w3AttInbox($this->w->manager))->last()['body'])->toContain('تصحيح البصمة');

    foreach ([$this->w->manager, $this->w->hr] as $approver) {
        w3ActingAs($approver);
        $step = $correction->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/approval-steps/{$step->id}/approve")->assertOk();
    }

    expect(collect(w3AttInbox($this->w->employee))->last())->toMatchArray([
        'kind' => 'approval.approved',
        'body' => 'The fingerprint correction request of Sara Ali was approved.',
    ]);
});
