<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Models\ComplaintAccessLog;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* Phase 9 (PDF §5: every authorized access is logged): list rows and attachment-list reads are access-logged too. */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('logs one "listed" entry per complaint shown in a list, for the reader only', function () {
    $a = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $b = CoreWorld::file($this->w->colleague, [$this->w->employee]);
    $hidden = CoreWorld::file($this->w->employee, [$this->w->itManager]); // confidential: not the IT manager's

    Sanctum::actingAs($this->w->itManager);
    $this->getJson('/api/v1/complaints?scope=handling')->assertOk()->assertJsonCount(2, 'data');

    $listed = ComplaintAccessLog::query()->where('action', 'listed')->where('user_id', $this->w->itManager->id);
    expect($listed->pluck('complaint_id')->all())->toEqualCanonicalizing([$a->id, $b->id])
        ->and($listed->first()?->meta)->toEqualCanonicalizing(['scope' => 'handling', 'as' => 'handler'])
        ->and(ComplaintAccessLog::query()->where('action', 'listed')->where('complaint_id', $hidden->id)->exists())->toBeFalse();
});

it('logs nothing for an empty list, and only the current page', function () {
    Sanctum::actingAs($this->w->ceo);
    $this->getJson('/api/v1/complaints')->assertOk()->assertJsonCount(0, 'data');
    expect(ComplaintAccessLog::query()->where('action', 'listed')->exists())->toBeFalse();

    foreach (range(1, 3) as $i) {
        CoreWorld::file($this->w->employee, [$this->w->colleague]);
    }
    Sanctum::actingAs($this->w->itManager);
    $this->getJson('/api/v1/complaints?per_page=2')->assertOk()->assertJsonCount(2, 'data');
    expect(ComplaintAccessLog::query()->where('action', 'listed')->count())->toBe(2);
});

it('logs the attachment-list read, and not when the reader may not see the complaint', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);

    Sanctum::actingAs($this->w->employee);
    $this->getJson("/api/v1/complaints/{$c->id}/attachments")->assertOk();
    Sanctum::actingAs($this->w->opsWorker);
    $this->getJson("/api/v1/complaints/{$c->id}/attachments")->assertNotFound();

    $entries = ComplaintAccessLog::query()->where('complaint_id', $c->id)->where('action', 'attachments_listed')->get();
    expect($entries)->toHaveCount(1)
        ->and($entries->first()?->user_id)->toBe($this->w->employee->id)
        ->and($entries->first()?->meta)->toBe(['as' => 'complainant']);
});
