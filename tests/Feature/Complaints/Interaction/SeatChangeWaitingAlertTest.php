<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\MoveComplaintsToDeputyOnCeoSeat;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/*
| RA-3 / V30 (2026-11-25): a complaint the Deputy CEO filed or is a party to is not moved to the Deputy when the CEO
| seat changes. Left in the CEO channel with the new CEO as a party, it waits there: the Deputy who FILED it gets the
| content-free "no eligible handler" alert once; when the Deputy is a party nobody is alerted in-app and the
| application log records the opaque reference only. Nobody gains access to it.
*/

beforeEach(function () {
    $this->travelTo('2026-11-25 10:00:00');
    $this->w = CoreWorld::build();
});

function sctStatus(User $u, string $id): int
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());

    return test()->getJson("/api/v1/complaints/{$id}")->status();
}

/** @return list<array<string, mixed>> the unhandled alerts of a user */
function sctAlerts(User $u): array
{
    return DB::table('notifications')->where('notifiable_id', $u->id)->where('type', 'complaint_unhandled')->pluck('data')
        ->map(fn (string $d): array => json_decode($d, true))->all();
}

function sctSeatMovesTo(User $newCeo): void
{
    test()->w->ceo->removeRole('ceo');
    $newCeo->assignRole('ceo');
}

it('alerts the Deputy who filed it once, content-free, and grants nobody access', function () {
    $complaint = CoreWorld::file($this->w->deputy, [$this->w->colleague], ComplaintLevel::VeryConfidential);
    sctSeatMovesTo($this->w->colleague);
    app(MoveComplaintsToDeputyOnCeoSeat::class)->handle($this->w->colleague->fresh()); // a second run: no second alert

    $complaint->refresh();
    $alerts = sctAlerts($this->w->deputy);

    expect($complaint->channel)->toBe(ComplaintChannel::Ceo) // waits in its channel
        ->and($alerts)->toHaveCount(1)
        ->and($alerts[0]['subject_type'])->toBe('complaint_ref')
        ->and($alerts[0]['subject_id'])->not->toBe($complaint->id)
        ->and($alerts[0]['url_path'] ?? null)->toBeNull()
        ->and(json_encode($alerts[0], JSON_UNESCAPED_UNICODE))->not->toContain($complaint->id)->not->toContain((string) $complaint->number);

    expect(sctStatus($this->w->colleague, $complaint->id))->toBe(404)  // the new CEO, a party
        ->and(sctStatus($this->w->hr, $complaint->id))->toBe(404)       // HR never sees it
        ->and(sctStatus($this->w->admin, $complaint->id))->toBe(404);
});

it('alerts nobody in-app when the Deputy is a party, and logs the opaque reference only', function () {
    Log::spy();
    $complaint = CoreWorld::file($this->w->employee, [$this->w->deputy, $this->w->colleague], ComplaintLevel::Normal);
    sctSeatMovesTo($this->w->colleague);

    expect(Complaint::query()->findOrFail($complaint->id)->channel)->toBe(ComplaintChannel::Ceo)
        ->and(sctAlerts($this->w->deputy))->toBe([])
        ->and(DB::table('notifications')->where('type', 'complaint_unhandled')->count())->toBe(0);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => array_keys($context) === ['complaint_ref']
        && ! str_contains(json_encode($context) ?: '', $complaint->id))->once();
    expect(sctStatus($this->w->colleague, $complaint->id))->toBe(404);
});
