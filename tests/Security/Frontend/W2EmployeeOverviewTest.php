<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision W-2, docs/DECISIONS.md; F6, H-17, M-1; security review,
 * 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answer only (not from the implementation):
 * GET /api/v1/employees/{id}/overview: one call for the record tabs; EACH PART applies its own permission and masking;
 * a part the viewer may not see is ABSENT (not empty, not 403).
 * CONTRACT used here (part keys: DECIDED 2026-11-23, see overviewParts; never complaints, F8):
 * data.{part} == the `data` of the part's own endpoint, called by the same viewer; the part key is present ⇔ that
 * endpoint answers 200 to the viewer. An unknown part key fails (every part must be pinned to its source).
 * The overview of an employee the viewer may not open at all answers what GET employees/{id} answers (403 / 404).
 * So the aggregate can never be wider than the tabs: no salary for a non-viewer (F6), no restricted leave type for a
 * manager (H-17), no tab the viewer is refused.
 * Tagged: fails today (the route does not exist: 404).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

/** part key → its own endpoint ({id} = the employee). DECIDED (2026-11-23): these eleven parts; never complaints (F8). */
function overviewParts(): array
{
    return [
        'profile' => '/api/v1/employees/{id}',
        'contracts' => '/api/v1/employees/{id}/contracts',
        'documents' => '/api/v1/employees/{id}/documents',
        'leave_balances' => '/api/v1/employees/{id}/leave-balances',
        'custody' => '/api/v1/employees/{id}/custody',
        'schedule' => '/api/v1/employees/{id}/schedule',
        'job_history' => '/api/v1/employees/{id}/job-history',
        'evaluations' => '/api/v1/employees/{id}/evaluations/summary',
        'warnings' => '/api/v1/warnings?employee_id={id}',
        'thank_you_letters' => '/api/v1/thank-you-letters?employee_id={id}',
        'request_history' => '/api/v1/employees/{id}/request-history',
    ];
}

function overviewGet(User $viewer, string $uri): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($viewer->fresh());

    return test()->withHeaders(['Accept-Language' => 'en'])->getJson($uri);
}

/** @return list<string> the contract failures for one viewer × employee */
function overviewCompare(User $viewer, string $label, string $employeeId): array
{
    $base = "/api/v1/employees/{$employeeId}";
    $overview = overviewGet($viewer, "{$base}/overview");
    $record = overviewGet($viewer, $base);
    if ($record->status() !== 200) {
        return $overview->status() === $record->status() && in_array($overview->status(), [403, 404], true)
            ? []
            : ["{$label}: GET employees/{id} answers {$record->status()} but the overview answers {$overview->status()}"];
    }
    if ($overview->status() !== 200) {
        return ["{$label}: the overview answered {$overview->status()} (expected 200)"];
    }
    $data = (array) $overview->json('data');
    $fail = [];
    foreach (array_keys($data) as $key) {
        if (str_contains((string) $key, 'complaint')) {
            $fail[] = "{$label}: the overview carries a complaint part `{$key}` (F8: never)";
        }
    }
    foreach (array_diff(array_keys($data), array_keys(overviewParts())) as $unknown) {
        $fail[] = "{$label}: unknown overview part `{$unknown}` (pin it to its source endpoint)";
    }
    foreach (overviewParts() as $part => $uri) {
        $own = overviewGet($viewer, str_replace('{id}', $employeeId, $uri));
        $present = array_key_exists($part, $data);
        if ($own->status() !== 200) {
            if ($present) {
                $fail[] = "{$label}: part `{$part}` is present although its endpoint answers {$own->status()}";
            }

            continue;
        }
        if (! $present) {
            $fail[] = "{$label}: part `{$part}` is absent although its endpoint answers 200";

            continue;
        }
        if (json_encode($data[$part]) !== json_encode($own->json('data'))) {
            $fail[] = "{$label}: part `{$part}` differs from its endpoint's data (wider or differently masked)";
        }
    }

    return $fail;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
});

it('W-2: every part equals its own endpoint for the viewer, and is absent exactly where that endpoint refuses', function () {
    $target = $this->w->employee->employee_id; // IT, holds a contract with a salary, a sick leave and a custody (expWorld)
    $fail = [];
    foreach (['hr' => $this->w->hr, 'second HR' => $this->w->admin, 'IT head' => $this->w->itManager, 'GM head' => $this->w->gmManager,
        'self' => $this->w->employee, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy, 'storekeeper' => $this->x->sk] as $who => $viewer) {
        array_push($fail, ...overviewCompare($viewer, "{$who} → employee", $target));
    }
    array_push($fail, ...overviewCompare($this->w->hr, 'hr → own record', $this->w->hr->employee_id));
    expect($fail)->toBe([], "W-2: the overview is not the union of the viewer's own tabs:\n".implode("\n", $fail));
});

it('W-2: the overview of an employee the viewer may not open is refused like the record itself (never a partial body)', function () {
    $target = $this->w->employee->employee_id;
    foreach (['colleague' => $this->w->colleague, 'OPS worker' => $this->w->opsWorker, 'system admin' => $this->w->sysadmin] as $who => $viewer) {
        $r = overviewGet($viewer, "/api/v1/employees/{$target}/overview");
        $record = overviewGet($viewer, "/api/v1/employees/{$target}")->status();
        expect($r->status())->toBeIn([403, 404], "W-2: {$who} opened another employee's overview ({$r->status()})")
            ->and($r->status())->toBe($record, "W-2: {$who}: the overview answers {$r->status()}, the record {$record}");
    }
});

it('W-2: no salary value reaches a viewer who may not see salaries (F6), anywhere in the overview', function () {
    $target = $this->w->employee->employee_id;
    $salaries = array_map('strval', array_values($this->x->salary));
    foreach (['IT head' => $this->w->itManager, 'ceo' => $this->w->ceo, 'deputy' => $this->w->deputy] as $who => $viewer) {
        $r = overviewGet($viewer, "/api/v1/employees/{$target}/overview");
        expect($r->status())->toBe(200, "W-2: {$who} got {$r->status()}");
        $body = (string) $r->getContent();
        expect($body)->not->toContain('"salary"')->not->toContain('"current_salary"');
        foreach ($salaries as $s) {
            expect(str_contains($body, $s))->toBeFalse("W-2: {$who} reads a salary figure in the overview");
        }
    }
});
