<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (final security review, part A, 2026-11-25; severity MEDIUM; decided 2026-11-25). V30 seat-later rule
 * (MoveComplaintsToDeputyOnCeoSeat): an open complaint naming someone who LATER takes the CEO seat moves to the
 * Deputy CEO alone, but the move never checked that the Deputy may handle it. When the Deputy is the complainant or is
 * also accused, the complaint landed in the deputy_ceo channel whose only handler is excluded.
 * DECIDED (RA-3): when the CEO seat moves and the Deputy filed or is a party to the complaint, the complaint is NOT moved
 * to the deputy_ceo channel; it stays in its current channel.
 *  - A channel with handlers (HR / manager): they keep handling it.
 *  - The CEO channel with the new CEO a party (nobody eligible): it WAITS there; nobody gains access to its content.
 *    When the Deputy FILED it, the Deputy gets the content-free V22 "no eligible handler" alert (complaint_unhandled),
 *    once. When the Deputy is a PARTY, no in-app alert goes to anyone (alerting an accused, or HR, would reveal that
 *    the complaint exists); exactly one Log::warning is written, carrying the opaque complaint_ref only (no id, names
 *    or content).
 *  - Always: the new CEO gets 404.
 * Fixed and untagged 2026-11-25.
 */

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Services\ComplaintReference;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-25 10:00:00');
    $this->w = CoreWorld::build();
    $this->logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e): void {
        $this->logs[] = $e;
    });
});

function ra3Status(User $u, string $id): int
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());

    return test()->getJson("/api/v1/complaints/{$id}")->status();
}

/** @return list<string> the ids of the world's users who can open the complaint now */
function ra3Readers(CoreWorld|stdClass $w, string $id): array
{
    $ids = [];
    foreach (['employee', 'colleague', 'hr', 'hrStaff', 'admin', 'deputy', 'opsWorker', 'ceo', 'gmManager', 'itManager', 'sysadmin'] as $k) {
        if (ra3Status($w->{$k}, $id) === 200) {
            $ids[] = $w->{$k}->id;
        }
    }
    sort($ids);

    return $ids;
}

it('RA-3: when the accused takes the CEO seat and the Deputy filed or is accused, the complaint stays in its channel; never stranded silently', function (string $case, string $level) {
    $c = $case === 'deputy is the complainant'
        ? CoreWorld::file($this->w->deputy, [$this->w->colleague], ComplaintLevel::from($level))
        : CoreWorld::file($this->w->employee, [$this->w->deputy, $this->w->colleague], ComplaintLevel::from($level));
    $channel = $c->refresh()->channel->value;
    $readersBefore = ra3Readers($this->w, $c->id);
    $ref = app(ComplaintReference::class)->of($c->id);

    // The seat changes hands: the accused colleague becomes the CEO.
    $this->w->ceo->removeRole('ceo');
    $this->w->colleague->assignRole('ceo');

    $c->refresh();
    expect(ra3Status($this->w->colleague, $c->id))->toBe(404, "RA-3 ({$case}, {$level}): the new CEO sees a complaint about themselves")
        ->and($c->channel->value)->not->toBe('deputy_ceo', "RA-3 ({$case}, {$level}): the complaint was moved to the Deputy")
        ->and($c->channel->value)->toBe($channel, "RA-3 ({$case}, {$level}): the complaint left its channel")
        ->and($c->status->value)->not->toBe('closed');

    $readersAfter = ra3Readers($this->w, $c->id);
    expect(array_values(array_diff($readersAfter, $readersBefore)))->toBe([], "RA-3 ({$case}, {$level}): someone gained access to the complaint");

    $handlers = app(ComplaintVisibilityService::class)->handlers($c->load('parties.department'));
    $alerts = DB::table('notifications')->where('type', 'complaint_unhandled')->whereRaw("data->>'subject_id' = ?", [$ref])->get();

    if ($channel !== 'ceo') {
        expect($handlers)->not->toBe([], "RA-3 ({$case}, {$level}): channel {$channel} lost its handlers");

        return;
    }

    // The CEO channel with the new CEO a party: nobody is eligible; it waits.
    expect($handlers)->toBe([], "RA-3 ({$case}, {$level}): someone is a handler of a CEO-channel complaint about the new CEO");
    $secrets = ['Subject text', 'Description text', (string) $this->w->colleague->name, (string) $this->w->deputy->name, (string) $this->w->employee->name];

    if ($case === 'deputy is the complainant') {
        // The Deputy filed it: the Deputy alone gets the content-free alert, once.
        expect($alerts->pluck('notifiable_id')->all())->toBe([$this->w->deputy->id], "RA-3 ({$case}, {$level}): the alert did not go to the Deputy alone, once");
        foreach ($alerts as $alert) {
            foreach ([...$secrets, $level, (string) $c->id] as $secret) {
                expect(str_contains((string) $alert->data, $secret))->toBeFalse("RA-3 ({$case}, {$level}): the alert carries content ({$secret})");
            }
        }
        $this->w->colleague->assignRole('ceo'); // a later seat event never repeats it
        expect(DB::table('notifications')->where('type', 'complaint_unhandled')->whereRaw("data->>'subject_id' = ?", [$ref])->count())->toBe(1, "RA-3 ({$case}, {$level}): the alert was sent again");

        return;
    }

    // The Deputy is a party: no in-app alert to anyone; one log warning with the opaque reference only.
    expect($alerts)->toBeEmpty("RA-3 ({$case}, {$level}): an in-app alert revealed the complaint (".$alerts->pluck('notifiable_id')->implode(', ').')');
    $warnings = array_values(array_filter($this->logs, fn (MessageLogged $e): bool => $e->level === 'warning'
        && str_contains($e->message.' '.json_encode($e->context), $ref)));
    expect($warnings)->toHaveCount(1, "RA-3 ({$case}, {$level}): not exactly one log warning with the complaint reference");
    $text = $warnings[0]->message.' '.json_encode($warnings[0]->context, JSON_UNESCAPED_UNICODE);
    foreach ([...$secrets, (string) $c->id] as $secret) {
        expect(str_contains($text, $secret))->toBeFalse("RA-3 ({$case}, {$level}): the log warning carries more than the opaque reference ({$secret})");
    }
})->with(['deputy is the complainant', 'deputy is co-accused'])->with(['normal', 'very_confidential']);
