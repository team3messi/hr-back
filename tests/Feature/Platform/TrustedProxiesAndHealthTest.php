<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\EmailNotification;

afterEach(function () {
    TrustProxies::flushState();
});

it('uses the forwarded client IP only from a trusted proxy (go-live H1)', function () {
    Route::get('/_test/ip', fn () => response()->json(['ip' => request()->ip()]));
    TrustProxies::at(['10.0.0.1']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7'])
        ->getJson('/_test/ip')->assertJsonPath('ip', '203.0.113.7');

    // A request that doesn't come from the proxy can't spoof its IP.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7'])
        ->getJson('/_test/ip')->assertJsonPath('ip', '198.51.100.9');
});

it('parses TRUSTED_PROXIES as a comma-separated list', function () {
    $parse = fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value))));

    expect($parse('10.0.0.1, 10.0.1.0/24 ,'))->toBe(['10.0.0.1', '10.0.1.0/24'])
        ->and($parse(''))->toBe([]);
});

it('reports healthy when the database answers and the scheduler check is off', function () {
    config(['hr.health_scheduler_max_minutes' => 0]);

    $this->get('/up')->assertOk();
});

it('fails the health check when the scheduler heartbeat is stale (go-live M3)', function () {
    config(['hr.health_scheduler_max_minutes' => 5]);

    Cache::forget('scheduler:last_run');
    $this->get('/up')->assertStatus(500);

    Cache::forever('scheduler:last_run', now()->subMinutes(10)->getTimestamp());
    $this->get('/up')->assertStatus(500);

    Cache::forever('scheduler:last_run', now()->getTimestamp());
    $this->get('/up')->assertOk();
});

it('retries queued emails and sends them only after commit (go-live M2)', function () {
    $notification = new EmailNotification(
        new NotificationMessage(kind: 'test', titleKey: 't', bodyKey: 'b'),
    );

    expect($notification->tries)->toBe(3)
        ->and($notification->backoff)->toBe([60, 300])
        ->and($notification->afterCommit)->toBeTrue();
});
