<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (F3, the decisions item 4 "disclosure through flags" and item 5). "Complaint resources
 * expose only flags the viewer could learn anyway; records the viewer may not see are never returned, so no flag exists
 * for them." The complainant does not see the channel, the minimum (forced) level, the handler's identity or the
 * history; a handler does not learn more about the parties than the resource already shows.
 * Scenario: abilities could leak what the resource masks, e.g. `forward: true` only on a department_manager-channel
 * complaint, `take` / `close` differing by channel, `raise` revealing a forced minimum level, or a handler flag that
 * changes with who is accused.
 * SAFE behaviour:
 * - for the COMPLAINANT, complaints that differ only in channel / forced level / which handler holds them (while the
 * complainant's own visible fields - level, status - are the same) carry IDENTICAL abilities, on the show and on the
 * list row; handler-only actions (forward, take, assign, close, disclose, view_access_log) are false for the
 * complainant whatever the channel;
 * - a HANDLER's abilities on complaints that differ only in who the parties are (same channel, level and status) are
 * identical;
 * - every complaint resource (show, every list row, the minimal disclosed view) carries the full key set for every
 * viewer; the disclosed view's flags are all false;
 * - a complaint the viewer may not see answers 404 and is absent from their list (guard: already true, must stay).
 * Contract note: complaint keys per the API contract (docs/DECISIONS.md): raise, forward, take, assign, close, disclose, messages, attachments,
 * view_messages, view_attachments, view_access_log. NOTE: the complainant's resource does show `handled_by` (a channel
 * label: "Department manager" / "Administration & HR" / ...), so the channel pair below compares flags only, as the
 * F3 rule is "no flag reveals more than the viewer sees", and none of the complainant's own actions depend on the
 * channel.
 * Tagged tests FAIL today (no `abilities` on complaint resources); the guard passes.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\DiscloseComplaint;
use Modules\Complaints\Actions\ForwardComplaint;
use Modules\Complaints\Actions\TakeComplaint;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\Complaint;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Complaints/LegacyCeoComplaintSupport.php'; // V30 (4): complaints against the CEO filed before V30

require_once __DIR__.'/F3AbilitiesHarness.php';

const F3C_KEYS = ['raise', 'forward', 'take', 'assign', 'close', 'disclose', 'messages', 'attachments', 'view_messages', 'view_attachments', 'view_access_log'];
const F3C_HANDLER_ONLY = ['forward', 'take', 'assign', 'close', 'disclose', 'view_access_log'];

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

/** @return array{show: mixed, row: mixed, status: int} the viewer's abilities on the show and on their list row */
function f3cAbilities($test, User $viewer, Complaint $c): array
{
    f3As($viewer);
    $show = $test->getJson("/api/v1/complaints/{$c->id}");
    $row = null;
    $list = $test->getJson('/api/v1/complaints?per_page=100');
    foreach ((array) $list->json('data') as $candidate) {
        if (($candidate['id'] ?? null) === $c->id) {
            $row = $candidate;
        }
    }

    return ['show' => $show->json('data.abilities'), 'row' => $row === null ? 'absent' : ($row['abilities'] ?? null), 'status' => $show->status()];
}

/** Problems with one abilities object: missing / non-bool keys. */
function f3cShape(string $where, mixed $abilities): array
{
    if (! is_array($abilities)) {
        return ["{$where}: no abilities object"];
    }
    $problems = [];
    foreach (F3C_KEYS as $k) {
        if (! array_key_exists($k, $abilities) || ! is_bool($abilities[$k])) {
            $problems[] = "{$where}: key {$k} missing or not bool";
        }
    }

    return $problems;
}

it('F3: the complainant\'s flags are identical whatever channel, forced level or handler the complaint has', function () {
    $w = $this->w;

    // Pair 1: normal, open, department_manager channel vs normal, open, forwarded to the HR channel.
    $dm = CoreWorld::file($w->employee, [$w->colleague]);
    $fwd = CoreWorld::file($w->employee, [$w->colleague]);
    app(ForwardComplaint::class)->handle($fwd, $w->itManager);
    // Pair 2: confidential because the accused is a manager (forced minimum level) vs confidential chosen by the complainant.
    $forced = CoreWorld::file($w->employee, [$w->gmManager]);
    $chosen = CoreWorld::file($w->employee, [$w->colleague], ComplaintLevel::Confidential);
    // Pair 3: in progress, taken by the department head vs in progress, taken by HR after forwarding.
    $takenDm = CoreWorld::file($w->employee, [$w->colleague]);
    app(TakeComplaint::class)->handle($takenDm, $w->itManager);
    $takenHr = CoreWorld::file($w->employee, [$w->colleague]);
    app(ForwardComplaint::class)->handle($takenHr, $w->itManager);
    app(TakeComplaint::class)->handle($takenHr->refresh(), $w->hr);

    $problems = [];
    $pairs = ['department_manager vs hr channel (open)' => [$dm, $fwd], 'forced vs chosen confidential' => [$forced, $chosen],
        'taken by the department head vs by HR' => [$takenDm, $takenHr]];
    foreach ($pairs as $name => [$a, $b]) {
        $ra = f3cAbilities($this, $w->employee, $a->refresh());
        $rb = f3cAbilities($this, $w->employee, $b->refresh());
        foreach (['A' => $ra, 'B' => $rb] as $side => $r) {
            expect($r['status'])->toBe(200, "setup: the complainant cannot open complaint {$side} of pair '{$name}'");
            array_push($problems, ...f3cShape("{$name} {$side} (show)", $r['show']));
            if ($r['row'] !== 'absent' && $r['row'] !== $r['show']) {
                $problems[] = "{$name} {$side}: list row abilities ".json_encode($r['row']).' differ from show '.json_encode($r['show']);
            }
            foreach (F3C_HANDLER_ONLY as $k) {
                if (is_array($r['show']) && ($r['show'][$k] ?? null) !== false) {
                    $problems[] = "{$name} {$side}: handler-only flag {$k} is ".json_encode($r['show'][$k] ?? null).' for the complainant (must be false)';
                }
            }
        }
        if (is_array($ra['show']) && is_array($rb['show']) && $ra['show'] != $rb['show']) {
            $problems[] = "{$name}: the complainant's abilities differ (".json_encode($ra['show']).' vs '.json_encode($rb['show']).'): a flag reveals the channel / forced level / handler';
        }
    }

    expect($problems)->toBe([], "F3 complaint disclosure (complainant):\n".implode("\n", $problems));
});

it('F3: a handler\'s flags do not depend on who the parties of the complaint are', function () {
    $w = $this->w;

    // Same channel, level and status; only the accused person differs.
    $pairs = [
        'hr on two HR-channel complaints by a manager' => [$w->hr, CoreWorld::file($w->itManager, [$w->employee]), CoreWorld::file($w->itManager, [$w->colleague])],
        'second HR member on the same pair' => [$w->admin, null, null],
        'department head on two department_manager complaints' => [$w->itManager, CoreWorld::file($w->employee, [$w->colleague]), CoreWorld::file($w->colleague, [$w->employee])],
    ];
    $pairs['second HR member on the same pair'][1] = $pairs['hr on two HR-channel complaints by a manager'][1];
    $pairs['second HR member on the same pair'][2] = $pairs['hr on two HR-channel complaints by a manager'][2];

    $problems = [];
    foreach ($pairs as $name => [$handler, $a, $b]) {
        $ra = f3cAbilities($this, $handler, $a->refresh());
        $rb = f3cAbilities($this, $handler, $b->refresh());
        expect($ra['status'])->toBe(200, "setup: {$name}: complaint A not visible")->and($rb['status'])->toBe(200, "setup: {$name}: complaint B not visible");
        array_push($problems, ...f3cShape("{$name} A", $ra['show']), ...f3cShape("{$name} B", $rb['show']));
        if (is_array($ra['show']) && is_array($rb['show']) && $ra['show'] != $rb['show']) {
            $problems[] = "{$name}: abilities differ with the parties (".json_encode($ra['show']).' vs '.json_encode($rb['show']).')';
        }
        foreach (['A' => $ra, 'B' => $rb] as $side => $r) {
            if ($r['row'] !== 'absent' && $r['row'] !== $r['show']) {
                $problems[] = "{$name} {$side}: list row abilities differ from show";
            }
        }
    }

    expect($problems)->toBe([], "F3 complaint disclosure (handler):\n".implode("\n", $problems));
});

it('F3: every complaint resource carries the full key set for every viewer, and the disclosed view is all false', function () {
    $w = $this->w;
    CoreWorld::file($w->employee, [$w->colleague]);
    CoreWorld::file($w->itManager, [$w->employee]);
    CoreWorld::file($w->employee, [$w->hrStaff]);           // very confidential → CEO
    secLegacyCeoComplaint($w->colleague, $w->ceo);              // ceo_accused → Deputy CEO
    $closed = CoreWorld::file($w->employee, [$w->colleague]);
    app(CloseComplaint::class)->handle($closed, $w->itManager, 'Solved');
    app(DiscloseComplaint::class)->handle($closed->refresh(), $w->itManager, [(string) $w->colleague->employee_id]);

    $problems = [];
    $rows = 0;
    foreach (['employee' => $w->employee, 'colleague' => $w->colleague, 'itManager' => $w->itManager, 'hr' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo, 'deputy' => $w->deputy] as $who => $viewer) {
        f3As($viewer);
        foreach ((array) $this->getJson('/api/v1/complaints?per_page=100')->json('data') as $row) {
            $rows++;
            array_push($problems, ...f3cShape("{$who} list row {$row['id']}", $row['abilities'] ?? null));
        }
    }

    f3As($w->colleague); // disclosed to the accused colleague after closing
    $disclosed = $this->getJson("/api/v1/complaints/{$closed->id}")->assertOk();
    expect($disclosed->json('data.viewer_role'))->toBe('disclosed', 'setup: the disclosed view was not served');
    $flags = $disclosed->json('data.abilities');
    array_push($problems, ...f3cShape('disclosed view', $flags));
    if (is_array($flags) && array_filter($flags, fn ($v) => $v !== false) !== []) {
        $problems[] = 'disclosed view: some flags are not false: '.json_encode($flags);
    }

    expect($rows)->toBeGreaterThanOrEqual(6, 'setup: too few list rows')
        ->and($problems)->toBe([], "F3 complaint key set:\n".implode("\n", array_slice($problems, 0, 60)));
});

it('F3: a complaint the viewer may not see is never returned (404, absent from the list), so no flag exists for it', function () {
    $w = $this->w;
    $c = CoreWorld::file($w->employee, [$w->colleague]); // department_manager channel: only the complainant and $itManager see it

    $leaks = [];
    foreach (['accused colleague' => $w->colleague, 'gmManager' => $w->gmManager, 'hr' => $w->hr, 'admin' => $w->admin, 'ceo' => $w->ceo,
        'deputy' => $w->deputy, 'opsWorker' => $w->opsWorker, 'sysadmin' => $w->sysadmin] as $who => $viewer) {
        f3As($viewer);
        $show = $this->getJson("/api/v1/complaints/{$c->id}");
        if ($show->status() !== 404) {
            $leaks[] = "{$who}: GET complaints/{id} answered {$show->status()} (expected 404)";
        }
        if (str_contains((string) $show->getContent(), 'abilities')) {
            $leaks[] = "{$who}: the refusal body mentions abilities";
        }
        $list = $this->getJson('/api/v1/complaints?per_page=100');
        if ($list->status() === 200 && in_array($c->id, array_column((array) $list->json('data'), 'id'), true)) {
            $leaks[] = "{$who}: the complaint is in their list";
        }
    }

    expect($leaks)->toBe([], implode("\n", $leaks));
});
