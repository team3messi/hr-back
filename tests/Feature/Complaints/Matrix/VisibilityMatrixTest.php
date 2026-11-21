<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintReference;
use Modules\Identity\Models\User;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/MatrixDataset.php';
require_once __DIR__.'/MatrixHelpers.php';

/*
| THE Phase 5 visibility matrix (worker 4): every cell of MatrixDataset (15 viewer rows × 6 levels × their states),
| asserted on every surface: the ComplaintVisibility contract (canSee, viewerRole, visibleTo = lists, handledBy =
| counts), the HTTP detail, messages, attachments, access log and dashboard endpoints, and the notifications table.
| One test per (level, state) builds the organisation once and checks all 15 viewers; a failure names the cell.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00'); // a Sunday: a normal working day
});

/** @return array<string, array{string, string}> */
function cmxLevelStates(): array
{
    $cases = [];

    foreach (cmxLevels() as $level) {
        foreach (cmxStates($level) as $state) {
            $cases["{$level} {$state}"] = [$level, $state];
        }
    }

    return $cases;
}

it('enforces every cell of the visibility matrix', function (string $level, string $state) {
    $org = cmxOrg();
    $complaint = cmxScenario($org, $level, $state);
    $visibility = app(ComplaintVisibility::class);
    $isOpen = ! in_array($state, ['closed', 'disclosed'], true);

    foreach (cmxExpectations()[$level] as $viewer => $states) {
        $access = $states[$state];
        $user = cmxViewer($org, $level, $viewer);

        if ($access === '-' || ! $user instanceof User) {
            continue;
        }

        $cell = "[{$level} {$state} {$viewer} → {$access}]";
        $expectedRole = match ($access) {
            'V' => ViewerRole::Handler,
            'S' => ViewerRole::Complainant,
            'D' => ViewerRole::Disclosed,
            default => ViewerRole::None,
        };

        // The contract.
        expect($visibility->viewerRole($user, $complaint))->toBe($expectedRole, "{$cell} viewerRole")
            ->and($visibility->canSee($user, $complaint))->toBe($access !== 'H', "{$cell} canSee")
            ->and($visibility->visibleTo(Complaint::query(), $user)->whereKey($complaint->id)->exists())
            ->toBe(in_array($access, ['V', 'S'], true), "{$cell} lists (visibleTo)")
            ->and($visibility->handledBy(Complaint::query(), $user)->whereKey($complaint->id)->exists() && $isOpen)
            ->toBe($access === 'V' && $isOpen, "{$cell} handler counts (handledBy)");

        cmxActingAs($user);
        $id = $complaint->id;

        // Detail: 200 for V / S / D, 404 for everyone else (never 403).
        test()->getJson("/api/v1/complaints/{$id}")->assertStatus($access === 'H' ? 404 : 200);

        // Messages and attachments: the complainant and the handlers only.
        $conversation = in_array($access, ['V', 'S'], true) ? 200 : 404;
        test()->getJson("/api/v1/complaints/{$id}/messages")->assertStatus($conversation);
        test()->getJson("/api/v1/complaints/{$id}/attachments")->assertStatus($conversation);

        // The access log by complaint id: current handlers only (the Deputy CEO's oversight is checked below).
        test()->getJson("/api/v1/complaints/{$id}/access-log")->assertStatus($access === 'V' ? 200 : 404);

        // Dashboard: only a current handler counts it (and only while it's not closed).
        $dashboard = test()->getJson('/api/v1/complaints/dashboard')->assertOk();
        $handling = $dashboard->json('data.handling.open') + $dashboard->json('data.handling.in_progress');
        expect($handling)->toBe($access === 'V' && $isOpen ? 1 : 0, "{$cell} dashboard handling count");

        // Notifications: a hidden viewer has none about this complaint (incl. earlier handlers after a forward /
        // escalation: purged).
        if ($access === 'H') {
            $count = DB::table('notifications')->where('notifiable_id', $user->id)
                ->whereRaw("data->>'subject_id' = ?", [$id])->count();
            expect($count)->toBe(0, "{$cell} notifications");
        }
    }

    // V15: the Deputy CEO's oversight shows this complaint's entries under an opaque reference, never its id, level,
    // number or people, unless the Deputy CEO handles it; and never at all when the Deputy CEO is accused (DF).
    $deputy = $org['users']['DEP'];
    cmxActingAs($deputy);
    $oversight = test()->getJson('/api/v1/complaint-access-logs?per_page=100')->assertOk();
    $ref = app(ComplaintReference::class)->of($complaint->id);
    $rows = collect($oversight->json('data'))->where('complaint_ref', $ref);
    $deputyHandles = $visibility->viewerRole($deputy, $complaint) === ViewerRole::Handler;

    if ($level === 'DF') {
        expect($rows)->toBeEmpty('[DF] the accused Deputy CEO sees no oversight entry')
            ->and($oversight->getContent())->not->toContain($ref);
    } else {
        expect($rows)->not->toBeEmpty("[{$level} {$state}] oversight entries");
    }

    if (! $deputyHandles) {
        expect($oversight->getContent())->not->toContain($complaint->id)->not->toContain($complaint->number)
            ->and($rows->pluck('complaint_id')->filter()->all())->toBe([])
            ->and($rows->pluck('meta')->filter(fn ($m) => $m !== [])->all())->toBe([])
            ->and($rows->pluck('user_id')->filter()->intersect([$org['users']['P']->id, $org['users'][cmxAccusedKey($level)]->id])->all())->toBe([]);
    }

    // Nothing about complaints ever reaches the general audit log (HR and system_admin read it).
    expect(AuditLog::query()->where('subject_id', $complaint->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('subject_type', 'like', '%omplaint%')->exists())->toBeFalse();
})->with(cmxLevelStates());
