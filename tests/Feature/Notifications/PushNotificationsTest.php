<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\PushSubscriptionController;
use Modules\Notifications\Jobs\SendWebPush;
use Modules\Notifications\Listeners\QueueWebPush;
use Modules\Notifications\Models\PushSubscription;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Notifications\Push\PushSender;

require_once __DIR__.'/../Employees/Support/helpers.php';

/** Records pushes instead of calling push services. */
final class FakePushSender implements PushSender
{
    /** @var list<array{endpoints: list<string>, payload: array<string, mixed>}> */
    public array $sent = [];

    /** @var list<string> */
    public array $gone = [];

    public function __construct(public bool $configured = true) {}

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function send(iterable $subscriptions, array $payload): array
    {
        $endpoints = [];

        foreach ($subscriptions as $subscription) {
            $endpoints[] = $subscription->endpoint;
        }

        $this->sent[] = ['endpoints' => $endpoints, 'payload' => $payload];

        return $this->gone;
    }
}

beforeEach(function () {
    // Guard: registers the routes only if the Notifications module has not (it does today).
    if (! Route::has('push-subscriptions.store')) {
        Route::prefix('api/v1')->middleware(['api', 'auth:sanctum', 'account.usable'])->group(function (): void {
            Route::get('push/vapid-public-key', [PushSubscriptionController::class, 'vapidPublicKey'])->name('push.vapid-public-key');
            Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
            Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');
        });
        app('router')->getRoutes()->refreshNameLookups();
    }

    if (! Event::hasListeners(NotificationSent::class)) {
        Event::listen(NotificationSent::class, [QueueWebPush::class, 'handle']);
    }

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->push = new FakePushSender;
    app()->instance(PushSender::class, $this->push);
    $this->user = userWithRoles();
    config(['hr.push.allowed_endpoint_hosts' => [...config()->array('hr.push.allowed_endpoint_hosts'), 'push.example.test']]); // G-30 allowlist: the test push service
    $this->subscription = ['endpoint' => 'https://push.example.test/abc', 'keys' => ['p256dh' => 'BPk3x_-Q', 'auth' => 'aXr0=']];
});

it('gives the VAPID public key only when push is configured', function () {
    config(['hr.push.vapid_public_key' => 'PUBLIC']);
    $this->actingAs($this->user)->getJson('/api/v1/push/vapid-public-key')->assertOk()->assertExactJson(['enabled' => true, 'public_key' => 'PUBLIC']);

    $this->push->configured = false;
    $this->actingAs($this->user)->getJson('/api/v1/push/vapid-public-key')->assertOk()->assertExactJson(['enabled' => false, 'public_key' => null]);

    auth()->forgetGuards();
    $this->getJson('/api/v1/push/vapid-public-key')->assertUnauthorized();
});

it('subscribes idempotently, moves an endpoint to the latest user, and unsubscribes only one\'s own', function () {
    $this->actingAs($this->user)->postJson('/api/v1/push-subscriptions', $this->subscription)->assertNoContent();
    $this->actingAs($this->user)->postJson('/api/v1/push-subscriptions', $this->subscription)->assertNoContent();

    $row = PushSubscription::query()->sole();
    expect($row->user_id)->toBe($this->user->id)
        ->and($row->endpoint_hash)->toBe(hash('sha256', 'https://push.example.test/abc'))
        ->and($row->p256dh)->toBe('BPk3x_-Q');

    $other = userWithRoles();
    $this->actingAs($other)->postJson('/api/v1/push-subscriptions', $this->subscription)->assertNoContent();
    expect(PushSubscription::query()->sole()->user_id)->toBe($other->id);

    $this->actingAs($this->user)->deleteJson('/api/v1/push-subscriptions', ['endpoint' => $this->subscription['endpoint']])->assertNoContent();
    expect(PushSubscription::query()->count())->toBe(1);

    $this->actingAs($other)->deleteJson('/api/v1/push-subscriptions', ['endpoint' => $this->subscription['endpoint']])->assertNoContent();
    expect(PushSubscription::query()->count())->toBe(0);
});

it('validates the subscription', function () {
    $this->actingAs($this->user)->postJson('/api/v1/push-subscriptions', ['endpoint' => 'http://insecure.test/x', 'keys' => ['p256dh' => 'a b']])
        ->assertUnprocessable()->assertJsonValidationErrors(['endpoint', 'keys.p256dh', 'keys.auth']);
});

it('queues a push for every in-app notification, with no grades or extra data beyond title, body and link', function () {
    Queue::fake();
    $message = new NotificationMessage('test.kind', 'department_reports.already_submitted', 'department_reports.already_submitted', urlPath: '/x/1');

    app(Notifier::class)->send([$this->user], $message);

    Queue::assertPushed(SendWebPush::class, 1);
    Queue::assertPushed(SendWebPush::class, fn (SendWebPush $job) => $job->userId === $this->user->id
        && array_keys($job->payload) === ['id', 'kind', 'title', 'body', 'url_path']
        && $job->payload['url_path'] === '/x/1'
        && $job->payload['id'] === $this->user->notifications()->sole()->id);
});

it('pushes only a generic text for confidential kinds (complaints, warnings, evaluations)', function () {
    Queue::fake();

    foreach (['complaint_submitted', 'warning_recorded', 'performance.evaluation_submitted'] as $kind) {
        app(Notifier::class)->send([$this->user], new NotificationMessage($kind, 'department_reports.notifications.month_end.title', 'department_reports.notifications.month_end.body', urlPath: '/x'));
    }

    Queue::assertPushed(SendWebPush::class, 3);
    Queue::assertPushed(SendWebPush::class, fn (SendWebPush $job) => $job->payload['kind'] === 'confidential'
        && $job->payload['title'] === __('push.confidential.title')
        && $job->payload['body'] === __('push.confidential.body')
        && $job->payload['url_path'] === '/x');
    Queue::assertNotPushed(SendWebPush::class, fn (SendWebPush $job) => $job->payload['kind'] !== 'confidential');
});

it('queues nothing while push is not configured', function () {
    Queue::fake();
    $this->push->configured = false;

    app(Notifier::class)->send([$this->user], new NotificationMessage('test.kind', 'a', 'b'));

    Queue::assertNotPushed(SendWebPush::class);
});

it('sends to every subscription of the user and deletes expired ones', function () {
    $this->actingAs($this->user)->postJson('/api/v1/push-subscriptions', $this->subscription)->assertNoContent();
    $this->actingAs($this->user)->postJson('/api/v1/push-subscriptions', [...$this->subscription, 'endpoint' => 'https://push.example.test/gone'])->assertNoContent();
    $this->push->gone = ['https://push.example.test/gone'];

    (new SendWebPush($this->user->id, ['title' => 'T']))->handle($this->push);

    expect($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0]['endpoints'])->toHaveCount(2)
        ->and(PushSubscription::query()->pluck('endpoint')->all())->toBe(['https://push.example.test/abc'])
        ->and(PushSubscription::query()->sole()->last_used_at)->not->toBeNull();
});
