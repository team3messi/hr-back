<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Complaints/. P-C01 (10 filings / h, 30 messages-or-attachments / h, per user).
 * Code: src/Modules/Complaints/Providers/Registrars/CoreRegistrar.php:35-40 (limiters keyed by user id, IP fallback);
 *       routes/interaction.php:21,24 (messages + attachments share complaints-posting); routes/complaints.php:15.
 * Attempts: (a) split the budget between messages and attachments; (b) change IP (X-Forwarded-For / REMOTE_ADDR);
 * (c) another user on the same IP must NOT be throttled (key is the user, not the IP); (d) the handler and the
 * complainant have separate budgets.
 * SAFE: (a) the 31st posting (messages + attachments together) → 429; (b) still 429 from a new IP; (c) 201 for the
 * other user; (d) the complainant is not throttled by the handler's posts.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    Notification::fake();
    Storage::fake('local');
    $this->w = CoreWorld::build();
});

function pcbFiling(string $accusedEmployeeId): array
{
    return ['level' => 'normal', 'accused' => [['type' => 'employee', 'id' => $accusedEmployeeId]], 'subject' => 'S', 'description' => 'D'];
}

it('BYPASS P-C01: messages and attachments share one 30/h budget', function () {
    Sanctum::actingAs($this->w->employee);
    $id = $this->postJson('/api/v1/complaints', pcbFiling($this->w->colleague->employee_id))->assertCreated()->json('data.id');
    $statuses = [];
    for ($i = 0; $i < 20; $i++) {
        $statuses[] = $this->postJson("/api/v1/complaints/{$id}/messages", ['body' => "Message {$i}"])->status();
    }
    for ($i = 0; $i < 12; $i++) {
        $statuses[] = $this->post("/api/v1/complaints/{$id}/attachments", ['file' => UploadedFile::fake()->create("a{$i}.pdf", 5, 'application/pdf')], ['Accept' => 'application/json'])->status();
    }
    expect(array_slice($statuses, 0, 30))->not->toContain(429)
        ->and($statuses[30])->toBe(429, 'BYPASS P-C01: the 31st posting (messages + attachments) was accepted: '.json_encode($statuses));
});

it('BYPASS P-C01: changing IP does not reset a user\'s filing budget; another user on the same IP is not throttled', function () {
    Sanctum::actingAs($this->w->employee);
    for ($i = 0; $i < 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/api/v1/complaints', pcbFiling($this->w->colleague->employee_id))->assertCreated();
    }
    $other = $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->withHeader('X-Forwarded-For', '10.8.8.8')
        ->postJson('/api/v1/complaints', pcbFiling($this->w->colleague->employee_id));
    expect($other->status())->toBe(429, 'BYPASS P-C01: a new IP resets the filing budget');

    Sanctum::actingAs($this->w->colleague);
    expect($this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/api/v1/complaints', pcbFiling($this->w->employee->employee_id))->status())
        ->toBe(201, 'P-C01: another user on the same IP is throttled (the key must be the user)');
});

it('BYPASS P-C01: the handler\'s budget is the handler\'s own (the complainant is not throttled by it)', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]); // normal → IT head handles
    Sanctum::actingAs($this->w->itManager);
    $statuses = [];
    for ($i = 0; $i < 31; $i++) {
        $statuses[] = $this->postJson("/api/v1/complaints/{$c->id}/messages", ['body' => "H {$i}"])->status();
    }
    expect($statuses[0])->toBe(201, 'setup: the handler cannot post: '.json_encode($statuses))
        ->and($statuses[30])->toBe(429, 'BYPASS P-C01: the handler is not throttled');

    Sanctum::actingAs($this->w->employee);
    expect($this->postJson("/api/v1/complaints/{$c->id}/messages", ['body' => 'C'])->status())->toBe(201);
});
