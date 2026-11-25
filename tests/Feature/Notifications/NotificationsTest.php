<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\EmailNotification;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Notifications\Notifier;
use Modules\Organization\Models\Department;
use Modules\Requests\Models\FaultReport;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function sampleNotificationMessage(string $item = 'طابعة', string $id = '0195f3b0-0000-7000-8000-000000000001'): NotificationMessage
{
    return new NotificationMessage(
        kind: 'fault_report.status_changed',
        titleKey: 'notifications.fault_report.status_changed.title',
        bodyKey: 'notifications.fault_report.status_changed.body',
        params: ['item' => $item],
        translatedParams: ['status' => 'requests.fault_status.in_progress'],
        subjectType: 'fault_report',
        subjectId: $id,
        urlPath: "/fault-reports/{$id}",
    );
}

function notifyUser(User $user, ?NotificationMessage $message = null): void
{
    app(Notifier::class)->send([$user], $message ?? sampleNotificationMessage());
}

describe('Notifier', function () {
    it('stores the in-app notification in the recipient language, whatever the request language', function () {
        $arabic = userWithRoleList();
        $english = userWithRoleList();
        $english->update(['locale' => 'en']);
        app()->setLocale('en');

        app(Notifier::class)->send([$arabic, $english], sampleNotificationMessage());

        expect($arabic->notifications()->sole()->data)->toMatchArray([
            'kind' => 'fault_report.status_changed',
            'title' => 'تحديث بلاغ العطل',
            'body' => 'أصبحت حالة بلاغ العطل "طابعة": قيد المعالجة.',
            'subject_type' => 'fault_report',
            'url_path' => '/fault-reports/0195f3b0-0000-7000-8000-000000000001',
        ])
            ->and($english->notifications()->sole()->data)->toMatchArray([
                'title' => 'Fault report updated',
                'body' => 'Your fault report "طابعة" is now: In progress.',
                'params' => ['item' => 'طابعة', 'status' => 'In progress'],
            ]);
    });

    it('queues an email only for active users with an email address, in their language', function () {
        Notification::fake();
        $withEmail = userWithRoleList();
        $withEmail->update(['locale' => 'en']);
        $withoutEmail = tap(userWithRoleList())->update(['email' => null]);
        $inactive = tap(userWithRoleList())->update(['is_active' => false]);

        app(Notifier::class)->send([$withEmail, $withoutEmail, $inactive], sampleNotificationMessage());

        Notification::assertSentTo($withEmail, InAppNotification::class);
        Notification::assertSentTo($withEmail, EmailNotification::class, fn ($n, $channels, $notifiable, $locale) => $channels === ['mail'] && $locale === 'en');
        Notification::assertSentTo($withoutEmail, InAppNotification::class);
        Notification::assertNotSentTo($withoutEmail, EmailNotification::class);
        Notification::assertNothingSentTo($inactive);
        expect(new EmailNotification(sampleNotificationMessage()))->toBeInstanceOf(ShouldQueue::class);
    });

    it('sends one copy per user even if listed twice', function () {
        $user = userWithRoleList();

        app(Notifier::class)->send([$user, $user], sampleNotificationMessage());

        expect($user->notifications()->count())->toBe(1);
    });

    it('writes the email with the title, body and a link to hr-front', function () {
        config(['hr.frontend_url' => 'https://hr.example.test/']);
        $user = tap(userWithRoleList())->update(['locale' => 'en']);
        app()->setLocale('en');

        $mail = (new EmailNotification(sampleNotificationMessage()))->toMail($user);

        expect($mail->subject)->toBe('Fault report updated')
            ->and($mail->introLines)->toBe(['Your fault report "طابعة" is now: In progress.'])
            ->and($mail->actionUrl)->toBe('https://hr.example.test/fault-reports/0195f3b0-0000-7000-8000-000000000001');
    });

    it('actually delivers the email (sync queue in tests) in the recipient language', function () {
        $user = tap(userWithRoleList())->update(['locale' => 'en']);
        app()->setLocale('ar');

        notifyUser($user);

        $messages = app('mailer')->getSymfonyTransport()->messages();
        expect($messages)->toHaveCount(1)
            ->and($messages->first()->getOriginalMessage()->getSubject())->toBe('Fault report updated')
            ->and($messages->first()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($user->email);
    });
});

describe('GET notifications', function () {
    it('lists only my notifications, newest first, paginated', function () {
        $me = userWithRoleList();
        $this->travelTo('2026-11-18 09:00:00');
        notifyUser($me, sampleNotificationMessage('أول'));
        $this->travelTo('2026-11-19 09:00:00');
        notifyUser($me, sampleNotificationMessage('ثاني'));
        notifyUser(userWithRoleList());
        actingAsUser($me);

        $this->getJson('/api/v1/notifications?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.body', 'أصبحت حالة بلاغ العطل "ثاني": قيد المعالجة.')
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonStructure(['data' => [['id', 'kind', 'title', 'body', 'subject_type', 'subject_id', 'url_path', 'read_at', 'created_at']]]);
    });

    it('filters unread notifications', function () {
        $me = userWithRoleList();
        notifyUser($me);
        notifyUser($me);
        $me->notifications()->first()->markAsRead();
        actingAsUser($me);

        $this->getJson('/api/v1/notifications?unread=1')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/notifications')->assertJsonCount(2, 'data');
    });

    it('works for every role, including accounts without an employee record', function () {
        $admin = tap(User::factory()->create())->assignRole(Role::SystemAdmin->value);
        notifyUser($admin);
        actingAsUser($admin);

        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data');
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
    });
});

describe('unread count and marking as read', function () {
    it('counts my unread notifications', function () {
        $me = userWithRoleList();
        notifyUser($me);
        notifyUser($me);
        notifyUser(userWithRoleList());
        actingAsUser($me);

        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertExactJson(['data' => ['unread' => 2]]);
    });

    it('marks one notification as read, idempotently', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $me = userWithRoleList();
        notifyUser($me);
        $id = $me->notifications()->sole()->id;
        actingAsUser($me);

        $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('data.read_at', '2026-11-19T10:00:00+03:00');
        $this->travelTo('2026-11-19 11:00:00');
        $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('data.read_at', '2026-11-19T10:00:00+03:00');
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 0);
    });

    it('returns 404 for someone else\'s or an unknown notification', function () {
        $other = userWithRoleList();
        notifyUser($other);
        actingAsUser(userWithRoleList());

        $this->postJson('/api/v1/notifications/'.$other->notifications()->sole()->id.'/read')->assertNotFound();
        $this->postJson('/api/v1/notifications/not-a-uuid/read')->assertNotFound();

        expect($other->notifications()->sole()->read_at)->toBeNull();
    });

    it('marks all my notifications as read and leaves others untouched', function () {
        $me = userWithRoleList();
        $other = userWithRoleList();
        notifyUser($me);
        notifyUser($me);
        notifyUser($other);
        actingAsUser($me);

        $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertExactJson(['data' => ['marked' => 2]]);
        $this->postJson('/api/v1/notifications/read-all')->assertExactJson(['data' => ['marked' => 0]]);

        expect($other->unreadNotifications()->count())->toBe(1);
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/notifications/unread-count')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/read-all')->assertUnauthorized();
    });
});

describe('fault report notifications end to end', function () {
    it('tells Administration about a new report and the reporter about each status change, in their languages', function () {
        $department = Department::factory()->create();
        $reporter = userWithRoleList();
        $reporter->employee->update(['department_id' => $department->id]);
        $reporter->update(['locale' => 'en']);
        $admin = userWithRoleList(Role::Hr);

        actingAsUser($reporter);
        $id = $this->postJson('/api/v1/fault-reports', ['item_text' => 'مكيف', 'description' => 'لا يبرد'], ['Accept-Language' => 'ar'])
            ->assertCreated()->json('data.id');

        expect($admin->notifications()->sole()->data)->toMatchArray([
            'kind' => 'fault_report.submitted',
            'title' => 'بلاغ عطل جديد',
            'body' => 'أبلغ '.$reporter->employee->full_name_ar.' عن عطل: مكيف.',
            'subject_id' => $id,
            'url_path' => "/fault-reports/{$id}",
        ]);

        actingAsUser($admin);
        $this->postJson("/api/v1/fault-reports/{$id}/status", ['status' => 'closed_not_fault', 'note' => 'يعمل بشكل طبيعي'], ['Accept-Language' => 'ar'])->assertOk();

        expect($reporter->notifications()->sole()->data)->toMatchArray([
            'kind' => 'fault_report.status_changed',
            'title' => 'Fault report updated',
            'body' => 'Your fault report "مكيف" is now: Closed (not a fault). Note: يعمل بشكل طبيعي',
        ])
            ->and(FaultReport::query()->findOrFail($id)->status->value)->toBe('closed_not_fault');
    });
});
