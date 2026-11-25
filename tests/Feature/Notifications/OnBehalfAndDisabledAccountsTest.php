<?php

declare(strict_types=1);

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Actions\SetAccountActive;
use Modules\Leave\Models\LeaveType;
use Modules\Notifications\Jobs\SendWebPush;
use Modules\Notifications\Models\PushSubscription;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\EmailNotification;
use Modules\Notifications\Push\PushSender;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/../Requests/needs_helpers.php';

/*
| PDF §7-6 "submit on behalf … and notify the employee", for every request type on the approval
| engine; and disabled accounts receive nothing (push subscriptions removed, queued mail / push skipped).
*/
beforeEach(function (): void {
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = needsWorld();
    // A company-wide 08:00–16:00 schedule (fingerprint corrections need a scheduled day).
    ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
});

function onBehalfNotificationKind(string $type, stdClass $w): string
{
    actingAsUser($w->manager);
    $employeeId = $w->employee->employee_id;

    $response = match ($type) {
        'administrative_need' => test()->postJson('/api/v1/administrative-needs', ['employee_id' => $employeeId, 'title' => 'قرطاسية', 'description' => 'أقلام']),
        'leave_request' => test()->postJson('/api/v1/leave-requests', ['employee_id' => $employeeId, 'leave_type_id' => LeaveType::query()->where('code', 'unpaid')->value('id'), 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-07']),
        'fingerprint_correction' => test()->postJson('/api/v1/attendance/corrections', ['employee_id' => $employeeId, 'date' => '2026-11-30', 'requested_out' => '16:00', 'reason' => 'نسي البصمة']),
        'item_request' => test()->postJson('/api/v1/item-requests', ['employee_id' => $employeeId, 'lines' => [['item_id' => StoreItem::factory()->create()->id, 'quantity' => '1']]]),
        'memo' => test()->postJson('/api/v1/memos', ['employee_id' => $employeeId, 'type' => 'problem', 'subject' => 'عطل', 'body' => 'x']),
    };

    return $response->assertCreated()->json('data.id');
}

it('tells the employee once, with the real submitter, when a manager submits on their behalf', function (string $type): void {
    $this->w->employee->update(['locale' => 'en']);
    $id = onBehalfNotificationKind($type, $this->w);

    $told = DatabaseNotification::query()->where('notifiable_id', $this->w->employee->id)->where('type', 'approval.submitted_on_behalf')->get();
    expect($told)->toHaveCount(1)
        ->and($told[0]->data['subject_id'])->toBe($id)
        ->and($told[0]->data['body'])->toContain($this->w->manager->employee->full_name_en ?? $this->w->manager->employee->full_name_ar)
        ->and($told[0]->data['url_path'])->toBe("/requests/{$type}/{$id}")
        ->and(DatabaseNotification::query()->where('notifiable_id', $this->w->manager->id)->where('type', 'approval.submitted_on_behalf')->exists())->toBeFalse();
})->with(['administrative_need', 'leave_request', 'fingerprint_correction', 'item_request', 'memo']);

it('does not tell an employee about their own request, nor twice when the next step activates', function (): void {
    submitNeed($this->w->employee);
    expect(DatabaseNotification::query()->where('type', 'approval.submitted_on_behalf')->exists())->toBeFalse();

    $need = submitNeed($this->w->manager, ['employee_id' => $this->w->employee->employee_id]);
    actingAsUser($this->w->admin);
    $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/approve')->assertOk(); // completes; no new activation

    expect(DatabaseNotification::query()->where('type', 'approval.submitted_on_behalf')->where('notifiable_id', $this->w->employee->id)->count())->toBe(1);
});

it('removes the push subscriptions of a disabled account', function (): void {
    foreach ([$this->w->employee, $this->w->colleague] as $user) {
        PushSubscription::query()->create(['user_id' => $user->id, 'endpoint' => 'https://push.example/'.$user->id, 'endpoint_hash' => PushSubscription::hashOf('https://push.example/'.$user->id), 'p256dh' => 'k', 'auth' => 't']);
    }

    app(SetAccountActive::class)->handle($this->w->employee, false, $this->w->hr);

    expect(PushSubscription::query()->where('user_id', $this->w->employee->id)->exists())->toBeFalse()
        ->and(PushSubscription::query()->where('user_id', $this->w->colleague->id)->exists())->toBeTrue();
});

it('skips a queued mail or push when the account was disabled in the meantime', function (): void {
    $mail = new EmailNotification(new NotificationMessage(kind: 'x', titleKey: 'notifications.open', bodyKey: 'notifications.open'));
    expect($mail->shouldSend($this->w->employee, 'mail'))->toBeTrue();

    $this->w->employee->forceFill(['is_active' => false])->save();
    expect($mail->shouldSend($this->w->employee, 'mail'))->toBeFalse();

    PushSubscription::query()->create(['user_id' => $this->w->employee->id, 'endpoint' => 'https://push.example/e', 'endpoint_hash' => PushSubscription::hashOf('https://push.example/e'), 'p256dh' => 'k', 'auth' => 't']);
    $sender = Mockery::mock(PushSender::class);
    $sender->shouldNotReceive('send');
    $sender->shouldReceive('isConfigured')->andReturnTrue();
    (new SendWebPush($this->w->employee->id, ['title' => 'x']))->handle($sender);
});

it('sends nothing at all to an inactive account', function (): void {
    Notification::fake();
    $this->w->employee->forceFill(['is_active' => false])->save();
    onBehalfNotificationKind('administrative_need', $this->w);

    Notification::assertNothingSentTo($this->w->employee);
});
