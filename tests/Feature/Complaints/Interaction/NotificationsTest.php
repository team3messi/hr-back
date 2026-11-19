<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Complaints\Actions\TakeComplaint;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\EmailNotification;

require_once __DIR__.'/../Matrix/MatrixDataset.php';
require_once __DIR__.'/../Matrix/MatrixHelpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
});

/** @return list<array<string, mixed>> the in-app notifications of a user about a complaint */
function cmxNotificationsOf(User $user, string $complaintId): array
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->whereRaw("data->>'subject_id' = ?", [$complaintId])
        ->orderBy('created_at')->get()->map(fn ($row) => json_decode($row->data, true))->all();
}

it('notifies the handlers of a new complaint without any content', function () {
    $complaint = cmxScenario($this->org, 'C', 'open');

    foreach (['H1', 'A1', 'DIR'] as $key) {
        $data = cmxNotificationsOf($this->u[$key], $complaint->id);
        expect($data)->toHaveCount(1)
            ->and($data[0]['kind'])->toBe('complaint_needs_attention')
            ->and($data[0]['url_path'])->toBe('/complaints/'.$complaint->id);

        $text = json_encode($data[0]);
        expect($text)->not->toContain('Matrix subject')
            ->and($text)->not->toContain('Matrix description')
            ->and($text)->not->toContain($complaint->number)
            ->and($text)->not->toContain('confidential')
            ->and($text)->not->toContain($this->u['P']->name)
            ->and($text)->not->toContain($this->u['X']->name);
    }

    expect(cmxNotificationsOf($this->u['P'], $complaint->id))->toBe([]); // the complainant filed it: nothing to say yet
});

it('sends content-free emails too', function () {
    Notification::fake();
    $complaint = cmxScenario($this->org, 'C', 'open');

    Notification::assertSentTo($this->u['H1'], EmailNotification::class, function (EmailNotification $n) use ($complaint) {
        $mail = $n->toMail($this->u['H1']);
        $text = json_encode([$mail->subject, $mail->introLines, $mail->actionUrl]);

        return ! str_contains($text, 'Matrix') && ! str_contains($text, $complaint->number) && str_contains($text, $complaint->id);
    });
});

it('tells the other side about messages, never the author', function () {
    $complaint = cmxScenario($this->org, 'C', 'open');
    DB::table('notifications')->delete();

    cmxActingAs($this->u['P']);
    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Hello'])->assertCreated();
    expect(cmxNotificationsOf($this->u['H1'], $complaint->id))->toHaveCount(1)
        ->and(cmxNotificationsOf($this->u['H1'], $complaint->id)[0]['kind'])->toBe('complaint_handler_update')
        ->and(cmxNotificationsOf($this->u['P'], $complaint->id))->toBe([]);

    cmxActingAs($this->u['H1']);
    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Reply'])->assertCreated();
    expect(cmxNotificationsOf($this->u['P'], $complaint->id))->toHaveCount(1)
        ->and(cmxNotificationsOf($this->u['P'], $complaint->id)[0]['kind'])->toBe('complaint_complainant_update');

    // An internal note notifies the other handlers, never the complainant or its author.
    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Internal', 'audience' => 'internal'])->assertCreated();
    expect(cmxNotificationsOf($this->u['P'], $complaint->id))->toHaveCount(1)
        ->and(cmxNotificationsOf($this->u['A1'], $complaint->id))->toHaveCount(2)
        ->and(cmxNotificationsOf($this->u['H1'], $complaint->id))->toHaveCount(1);
});

it('tells the complainant about the closing, and the disclosed accused about the outcome', function () {
    $complaint = cmxScenario($this->org, 'C', 'disclosed');

    expect(collect(cmxNotificationsOf($this->u['P'], $complaint->id))->pluck('kind'))->toContain('complaint_closed')
        ->and(collect(cmxNotificationsOf($this->u['X'], $complaint->id))->pluck('kind')->all())->toBe(['complaint_disclosed'])
        ->and(cmxNotificationsOf($this->u['H1'], $complaint->id))->not->toBeEmpty(); // the needs-attention one stays (still a handler)
});

it('never notifies the CEO about normal or confidential complaints, nor Admin/HR about very confidential ones', function () {
    $n = cmxScenario($this->org, 'N', 'escalated');
    $c = cmxScenario($this->org, 'C', 'escalated');
    $vc = cmxScenario($this->org, 'VC', 'open');

    foreach ([$n, $c] as $complaint) {
        expect(cmxNotificationsOf($this->u['CEO'], $complaint->id))->toBe([])
            ->and(cmxNotificationsOf($this->u['DIR'], $complaint->id))->not->toBeEmpty();
    }

    foreach (['H1', 'A1', 'DIR'] as $key) {
        expect(cmxNotificationsOf($this->u[$key], $vc->id))->toBe([]);
    }
});

it('tells the rest of the pool about an internal note by the assigned handler', function () {
    $complaint = cmxScenario($this->org, 'C', 'open');
    app(TakeComplaint::class)->handle($complaint, $this->u['H1']);
    DB::table('notifications')->delete();

    cmxActingAs($this->u['H1']);
    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Note', 'audience' => 'internal'])->assertCreated();

    foreach (['A1', 'DIR'] as $key) {
        expect(collect(cmxNotificationsOf($this->u[$key], $complaint->id))->pluck('kind')->all())->toBe(['complaint_handler_update']);
    }

    expect(cmxNotificationsOf($this->u['H1'], $complaint->id))->toBe([])
        ->and(cmxNotificationsOf($this->u['P'], $complaint->id))->toBe([]);
});

it('notifies nobody when the only handler writes an internal note', function () {
    $complaint = cmxScenario($this->org, 'N', 'open'); // M1 alone
    DB::table('notifications')->delete();

    cmxActingAs($this->u['M1']);
    $this->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Note', 'audience' => 'internal'])->assertCreated();

    expect(DB::table('notifications')->count())->toBe(0);
});
