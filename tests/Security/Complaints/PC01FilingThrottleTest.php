<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Low item). Target area: tests/Security/Complaints/. P-C01.
 * Finding (docs/security/audit-2026-11.md §6.1): `POST /complaints` and `POST /complaints/{id}/messages` have no throttle; flooding
 * notifies handlers. Still open: src/Modules/Complaints/routes/*.php mount both under ['auth:sanctum',
 * 'account.usable'] only, and no RateLimiter is defined anywhere.
 * SAFE behaviour (audit text): a throttle "such as 10/hour per user on filing". contract notes (the exact limits are the
 * implementation's choice): filing gives 429 before the 30th filing in one hour; posting messages gives 429 before the 60th
 * message in one hour; the first request of each succeeds.
 * Fails today: every request is 201 (no 429 seen).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    Notification::fake();
    $this->w = CoreWorld::build();
});

function pc01Filing($test): array
{
    return ['level' => 'normal', 'accused' => [['type' => 'employee', 'id' => CoreWorld::employeeOf($test->w->colleague)->id]], 'subject' => 'S', 'description' => 'D'];
}

it('P-C01: filing complaints is throttled per user', function () {
    Sanctum::actingAs($this->w->employee);
    $statuses = [];
    for ($i = 0; $i < 30; $i++) {
        $statuses[] = $this->postJson('/api/v1/complaints', pc01Filing($this))->status();
    }

    expect($statuses[0])->toBe(201)
        ->and($statuses)->toContain(429);
});

it('P-C01: posting complaint messages is throttled per user', function () {
    Sanctum::actingAs($this->w->employee);
    $id = $this->postJson('/api/v1/complaints', pc01Filing($this))->assertCreated()->json('data.id');
    $statuses = [];
    for ($i = 0; $i < 60; $i++) {
        $statuses[] = $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => "Message {$i}"])->status();
    }

    expect($statuses[0])->toBe(201)
        ->and($statuses)->toContain(429);
});
