<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (§2 Dashboard = F1; decided D1–D6, 2026-11-22). Target: tests/Security/Dashboard/.
 * Written from docs/DECISIONS.md and the decided pins only (not from the implementation).
 * CONTRACT: GET /api/v1/dashboard → {data: {widgets: [{key, kind: count|value|grouped, value, link?, as_of}]}}.
 * - keys fixed per account type (D2); several account types → the union (D3);
 * - a `count` widget carries `link` = a relative API path with query ("/api/v1/…"), only to a PAGE-paginated list;
 * never the cursor feed (requests/feed) or a request history (D1). value == meta.total of GET link AS THE VIEWER;
 * - no restricted leave type (id, name) or leave reason for a department head / the CEO / the Deputy, in the widgets or
 * in the lists they link to (D6); never a salary value or sum (any viewer);
 * - complaint counters: the CEO's complaints_open == the total of the complaint list it links to (ComplaintVisibility:
 * a complaint naming the CEO as a party is never counted); the Deputy's complaint_monthly_counts links to
 * GET complaints/stats/monthly (D4);
 * - the system admin: 200 with no widget (never a 5xx).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Complaints/LegacyCeoComplaintSupport.php'; // V30 (4): complaints against the CEO filed before V30

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

/** @return array<string, list<string>> the pinned keys per account type (D2) */
function dshKeys(): array
{
    return [
        'employee' => ['my_leave_balance', 'my_pending_requests', 'my_attendance_today', 'my_unacknowledged_circulars'],
        'dept_head' => ['team_present_today', 'team_absent_today', 'team_late_today', 'team_on_leave_today', 'approvals_waiting', 'team_overdue_requests', 'evaluations_due'],
        'hr' => ['company_present_today', 'company_on_leave_today', 'hr_approvals_waiting', 'overdue_requests', 'contracts_ending_30d', 'renewal_cases_open', 'quarantined_punches', 'clearances_open', 'low_stock', 'letters_overdue'], // + X2
        'ceo' => ['headcount', 'attendance_rate_today', 'decisions_waiting', 'complaints_open'],
        'deputy' => ['headcount', 'attendance_rate_today', 'decisions_waiting', 'complaint_monthly_counts'],
        'storekeeper' => ['ready_to_hand_over', 'low_stock', 'pending_custody_returns'],
    ];
}

/** viewer → its account types in the expWorld (CoreWorld: hr also heads HRD; everyone with an employee record is an employee). */
function dshTypes(): array
{
    return [
        'employee' => ['employee'],
        'dept_head' => ['employee', 'dept_head'],
        'hr' => ['employee', 'hr', 'dept_head'],
        'ceo' => ['employee', 'ceo'],
        'deputy' => ['employee', 'deputy'],
        'storekeeper' => ['employee', 'storekeeper'],
    ];
}

/** @return list<array<string, mixed>> */
function dshWidgets(User $viewer): array
{
    Sanctum::actingAs($viewer->fresh());
    $r = test()->getJson('/api/v1/dashboard');
    expect($r->status())->toBe(200, 'DASH: GET dashboard answered '.$r->status());

    return array_values((array) $r->json('data.widgets'));
}

function dshLinkTotal(User $viewer, string $link): int
{
    expect($link)->toStartWith('/api/v1/', "DASH: link {$link} is not a relative API path")
        ->and($link)->not->toContain('requests/feed', "DASH: link {$link} points to the cursor feed")
        ->and(preg_match('#/employees/[^/]+/requests#', $link))->toBe(0, "DASH: link {$link} points to a request history");
    Sanctum::actingAs($viewer->fresh());
    $r = test()->getJson($link);
    expect($r->status())->toBe(200, "DASH: the viewer cannot open the list its counter links to ({$link} → {$r->status()})");
    $total = $r->json('meta.total');
    expect($total)->toBeInt("DASH: {$link} has no meta.total (not a page-paginated list)");

    return (int) $total;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

it('DASH: each account type gets its pinned widgets (union for several), each with key, kind and as_of', function () {
    $all = dshKeys();
    foreach (dshTypes() as $viewer => $types) {
        $widgets = dshWidgets(expViewer($this->x, $viewer));
        $keys = array_column($widgets, 'key');
        $allowed = array_merge(...array_map(fn (string $t): array => $all[$t], $types));
        $required = $all[$types[count($types) - 1]]; // the viewer's main account type
        expect(array_diff($required, $keys))->toBe([], "DASH: {$viewer} misses widgets")
            ->and(array_values(array_diff($keys, $allowed)))->toBe([], "DASH: {$viewer} gets widgets of an account type it does not have");
        foreach ($widgets as $w) {
            expect($w)->toHaveKeys(['key', 'kind', 'value', 'as_of'])
                ->and($w['kind'])->toBeIn(['count', 'value', 'grouped']);
        }
    }
});

it('DASH: every count widget == the total of the page-paginated list it links to, as the viewer', function () {
    foreach (array_keys(dshTypes()) as $viewer) {
        $user = expViewer($this->x, $viewer);
        foreach (dshWidgets($user) as $w) {
            if ($w['kind'] !== 'count') {
                continue;
            }
            expect($w['link'] ?? null)->toBeString("DASH: {$viewer}'s {$w['key']} has no link");
            $total = dshLinkTotal($user, (string) $w['link']);
            expect((int) $w['value'])->toBe($total, "DASH: {$viewer}'s {$w['key']} = {$w['value']}, its list {$w['link']} has {$total}");
        }
    }
});

it('DASH: headcount groups add up to the viewer\'s employee list; the attendance rate is a percentage', function () {
    foreach (['ceo', 'deputy'] as $viewer) {
        $user = expViewer($this->x, $viewer);
        $widgets = collect(dshWidgets($user))->keyBy('key');
        $head = $widgets['headcount'] ?? null;
        expect($head)->not->toBeNull()->and($head['kind'])->toBe('grouped');
        $sum = 0;
        foreach ((array) ($head['entries'] ?? $head['value']) as $group) {
            $sum += (int) ($group['count'] ?? $group['value'] ?? 0);
        }
        $listed = count(expApi($user, 'employees', ['status' => 'active'])['rows']);
        // grouped by department AND employment type: either one dimension adds up, or both (2x)
        expect(in_array($sum, [$listed, 2 * $listed], true))->toBeTrue("DASH: {$viewer}'s headcount adds up to {$sum}, its employee list has {$listed}");

        $rate = $widgets['attendance_rate_today'] ?? null;
        expect($rate)->not->toBeNull()->and($rate['kind'])->toBe('value')
            ->and((float) $rate['value'])->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(100.0);
    }
});

it('DASH (D6): no restricted leave type or leave reason for a head, the CEO or the Deputy, in widgets or linked lists; no salary for anyone', function () {
    $needles = expSensitiveNeedles($this->x); // the sick type id/names, the reason marker, every salary amount
    $salaries = array_values($this->x->salary);
    foreach (array_keys(dshTypes()) as $viewer) {
        $user = expViewer($this->x, $viewer);
        dshWidgets($user); // 200 first
        Sanctum::actingAs($user->fresh());
        $body = (string) $this->getJson('/api/v1/dashboard')->getContent();
        foreach ($salaries as $amount) {
            expect(str_contains($body, $amount))->toBeFalse("DASH: a salary value is on {$viewer}'s dashboard");
        }
        expect(mb_strtolower($body))->not->toContain('salary');
        if (! in_array($viewer, ['dept_head', 'ceo', 'deputy'], true)) {
            continue;
        }
        $texts = [$body];
        foreach (dshWidgets($user) as $w) {
            if (is_string($w['link'] ?? null)) {
                Sanctum::actingAs($user->fresh());
                $texts[] = (string) $this->getJson($w['link'])->getContent();
            }
        }
        foreach ($texts as $text) {
            foreach ($needles as $needle) {
                expect(str_contains($text, $needle))->toBeFalse("DASH: {$viewer} sees a restricted leave detail or a salary ({$needle})");
            }
        }
    }
});

it('DASH: the CEO\'s complaint counter == its complaint list and never counts a complaint naming the CEO', function () {
    $w = $this->x->w;
    CoreWorld::file($w->employee, [$w->colleague]);
    $ceo = expViewer($this->x, 'ceo');
    $before = collect(dshWidgets($ceo))->firstWhere('key', 'complaints_open');
    expect($before)->not->toBeNull()->and($before['kind'])->toBe('count');
    expect((int) $before['value'])->toBe(dshLinkTotal($ceo, (string) $before['link']));

    secLegacyCeoComplaint($w->employee, $w->ceo); // the CEO is a party: invisible to the CEO
    $this->travel(61)->seconds(); // past any cache
    $after = collect(dshWidgets($ceo))->firstWhere('key', 'complaints_open');
    expect((int) $after['value'])->toBe((int) $before['value'], 'DASH: a complaint naming the CEO changed the CEO\'s counter')
        ->and((int) $after['value'])->toBe(dshLinkTotal($ceo, (string) $after['link']));
});

it('DASH (D4): the Deputy\'s complaint_monthly_counts links to complaints/stats/monthly (numbers only)', function () {
    $deputy = expViewer($this->x, 'deputy');
    $m = collect(dshWidgets($deputy))->firstWhere('key', 'complaint_monthly_counts');
    expect($m)->not->toBeNull()->and($m['kind'])->toBe('grouped')
        ->and((string) ($m['link'] ?? ''))->toStartWith('/api/v1/complaints/stats/monthly');
    array_walk_recursive($m['value'], function ($v, $k): void {
        expect(is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{4}-\d{2}$|^\d+$/', $v) === 1) || in_array($k, ['month', 'key', 'level', 'channel', 'status'], true))
            ->toBeTrue('DASH: the Deputy\'s monthly counts carry a non-numeric value ('.json_encode([$k => $v]).')');
    });
    Sanctum::actingAs($deputy->fresh());
    $this->getJson((string) $m['link'])->assertOk();
});

it('DASH: the system admin gets 200 with no widget; an employee never gets HR, head or executive widgets', function () {
    $sa = expViewer($this->x, 'sysadmin');
    expect(dshWidgets($sa))->toBe([]);

    $keys = array_column(dshWidgets(expViewer($this->x, 'employee')), 'key');
    $foreign = array_merge(dshKeys()['dept_head'], dshKeys()['hr'], dshKeys()['ceo'], dshKeys()['deputy'], dshKeys()['storekeeper']);
    expect(array_values(array_intersect($keys, $foreign)))->toBe([]);
});

it('DASH (D3, M-9): a CEO who heads a department gets team widgets for that subtree only, never company-wide', function () {
    $w = $this->x->w;
    $w->ceo->removeRole('ceo'); // one CEO seat: the GM head takes it
    $ceo = $w->gmManager->fresh();
    $ceo->assignRole('ceo');
    $widgets = collect(dshWidgets($ceo->fresh()))->keyBy('key');
    expect($widgets->has('team_present_today'))->toBeTrue('DASH: the heading CEO lost its team widgets');
    foreach (dshKeys()['dept_head'] as $key) {
        $t = $widgets[$key] ?? null;
        if ($t === null || $t['kind'] !== 'count') {
            continue;
        }
        expect((int) $t['value'])->toBe(dshLinkTotal($ceo, (string) $t['link']), "DASH: {$key} of the heading CEO");
        expect((string) $t['link'])->not->toContain($w->ops->id, 'DASH: the heading CEO\'s team widget links to a department outside its subtree');
    }
});

it('DASH (update 1): every entry of a grouped widget == meta.total of its own link, as the viewer', function () {
    foreach (array_keys(dshTypes()) as $viewer) {
        $user = expViewer($this->x, $viewer);
        foreach (dshWidgets($user) as $w) {
            if ($w['kind'] !== 'grouped') {
                continue;
            }
            $entries = (array) ($w['entries'] ?? $w['value']);
            expect($entries)->not->toBe([], "DASH: {$viewer}'s grouped {$w['key']} has no entries");
            foreach ($entries as $e) {
                expect($e)->toHaveKeys(['key', 'value']);
                if (! is_string($e['link'] ?? null)) {
                    continue;
                }
                $total = dshLinkTotal($user, $e['link']);
                expect((int) $e['value'])->toBe($total, "DASH: {$viewer}'s {$w['key']}.{$e['key']} = {$e['value']}, its list {$e['link']} has {$total}");
            }
        }
    }
});

it('DASH (update 1/2): my_pending_requests and decisions_waiting are grouped with links; my balance and attendance carry no link', function () {
    $emp = collect(dshWidgets(expViewer($this->x, 'employee')))->keyBy('key');
    expect($emp['my_pending_requests']['kind'] ?? null)->toBe('grouped');
    foreach (['my_leave_balance', 'my_attendance_today'] as $key) {
        expect($emp[$key]['kind'] ?? null)->toBe('value')
            ->and($emp[$key]['link'] ?? null)->toBeNull("DASH: {$key} carries a link (it could expose a restricted type)");
    }
    // a head's own value widgets: no link either (its own restricted type must not leak through a link)
    $head = collect(dshWidgets(expViewer($this->x, 'dept_head')))->keyBy('key');
    expect($head['my_leave_balance']['link'] ?? null)->toBeNull();

    $ceo = collect(dshWidgets(expViewer($this->x, 'ceo')))->keyBy('key');
    $decisions = $ceo['decisions_waiting'] ?? null;
    expect($decisions)->not->toBeNull()->and($decisions['kind'])->toBe('grouped');
    $links = collect((array) ($decisions['entries'] ?? $decisions['value']))->pluck('link')->filter()->map(fn (string $l): string => explode('?', $l)[0])->values()->all();
    foreach (['/api/v1/approvals/inbox', '/api/v1/termination-requests', '/api/v1/password-reset-requests'] as $path) {
        expect($links)->toContain($path);
    }
});

// Security review (light review, 2026-11-22): the first test requires only the viewer's LAST account type, so e.g. HR's own
// widgets (hr + dept_head viewer) were never required. D3 = the union: every key of every account type the viewer holds.
it('DASH (D3, union): a viewer with several account types gets EVERY pinned key of each of them', function () {
    $all = dshKeys();
    foreach (dshTypes() as $viewer => $types) {
        $keys = array_column(dshWidgets(expViewer($this->x, $viewer)), 'key');
        foreach ($types as $type) {
            expect(array_values(array_diff($all[$type], $keys)))->toBe([], "DASH: {$viewer} misses the {$type} widgets");
        }
    }
});
