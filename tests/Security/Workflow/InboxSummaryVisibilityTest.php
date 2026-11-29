<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (inbox row summary, security review, 2026-11-25). Target: tests/Security/Workflow/.
 * CONTRACT (fixed by the owner, 2026-11-25): every row of GET /api/v1/approvals/inbox is
 *   {step_id, request_type (leave | store_item | administrative_need | fingerprint_correction | memo), subject_id,
 *   reference (document number or null), title (a short line in the request language built from the request's fields),
 *   requester {employee_id, name, department {id, name}}, submitted_at, step {position, kind, label}, status};
 *   meta.counts_by_type {leave, store_item, administrative_need, fingerprint_correction, memo} over the viewer's WHOLE
 *   inbox (not the page). Filter: `request_type` (`type` is an alias); an unknown value → 422 or an empty list.
 * Pinned:
 *  (1) H-17: a manager (and its delegate) never reads a restricted (medical) leave type's id, code or name anywhere in
 *      the row (title included); it is masked exactly as GET leave-requests/{id} shows it to that manager; HR sees it;
 *  (2) F6 / D6: no salary or financial field or value in any row, for any viewer;
 *  (3) complaints, warnings and evaluations are never inbox rows (not as a type, not as a subject);
 *  (4) a delegate sees exactly the delegator's step rows, masked the same way, and nothing beyond;
 *  (5) a row reaches only the step's current approver or delegate, whatever ?type=, paging or a bad type value;
 *  (6) meta.counts_by_type (whole inbox, any page) equals the filtered totals per type, adds up to the list total and
 *      equals the dashboard approval counters (cached up to 60 s, Q-D1); none of them counts a step the viewer can't
 *      act on;
 *  (7) requester / department names, step.label and the title follow the request language (Accept-Language ar / en).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Models\Complaint;
use Modules\Employees\Models\Contract;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\Warning;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Workflow\Models\Delegation;

require_once __DIR__.'/V29Support.php';

const ISV_SALARY = '987654.32';
const ISV_FINANCIAL_KEY = '/salary|wage|payroll|price|cost|allowance|bonus|financial|iqd/i';
const ISV_TYPES = ['leave', 'store_item', 'administrative_need', 'fingerprint_correction', 'memo'];

/** v29Submit's type keys → the request_type values of the inbox. */
function isvTypeOf(string $submitKey): string
{
    return $submitKey === 'item_request' ? 'store_item' : $submitKey;
}

function isvInbox(User $u, array $query = [], string $lang = 'en'): TestResponse
{
    v29As($u);

    return test()->getJson('/api/v1/approvals/inbox?'.http_build_query($query), ['Accept-Language' => $lang]);
}

/** @return list<array<string, mixed>> */
function isvRows(User $u, array $query = [], string $lang = 'en'): array
{
    $r = isvInbox($u, ['per_page' => 100, ...$query], $lang);
    expect($r->status())->toBe(200, 'setup: GET approvals/inbox answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 200));

    return array_values((array) $r->json('data'));
}

/** @param  list<array<string, mixed>>  $rows */
function isvSubjectIds(array $rows): array
{
    $ids = array_map(fn (array $row): mixed => $row['subject_id'] ?? null, $rows);
    sort($ids);

    return $ids;
}

/** meta.counts_by_type of $u's inbox for $query; its keys are exactly the five request types. */
function isvCounts(User $u, array $query = []): array
{
    $r = isvInbox($u, $query);
    expect($r->status())->toBe(200, 'setup: GET approvals/inbox answered '.$r->status());
    $counts = (array) $r->json('meta.counts_by_type');
    $keys = array_keys($counts);
    sort($keys);
    $expected = ISV_TYPES;
    sort($expected);
    expect($keys)->toBe($expected, 'INBOX: meta.counts_by_type does not have exactly the five request types: '.json_encode($counts));

    return array_map('intval', $counts);
}

/** The row of $subjectId in $u's inbox; fails when it is missing or lacks the summary. */
function isvRow(User $u, string $subjectId, string $lang = 'en'): array
{
    $rows = isvRows($u, [], $lang);
    $row = collect($rows)->first(fn (array $r): bool => ($r['subject_id'] ?? null) === $subjectId);
    expect($row)->not->toBeNull("INBOX: no row with subject_id = {$subjectId} (row keys: ".implode(',', array_keys($rows[0] ?? [])).')');
    isvAssertSummary($row);

    return $row;
}

/** The pinned summary shape of one row (the owner's exact contract). */
function isvAssertSummary(array $row): void
{
    $keys = array_keys($row);
    foreach (['step_id', 'request_type', 'subject_id', 'reference', 'title', 'requester', 'submitted_at', 'step', 'status'] as $key) {
        expect(in_array($key, $keys, true))->toBeTrue("INBOX: the row has no {$key} (keys: ".implode(',', $keys).')');
    }
    expect($row['step_id'])->toBeString('INBOX: step_id is not a string')
        ->and($row['request_type'])->toBeIn(ISV_TYPES, 'INBOX: unexpected request_type '.json_encode($row['request_type']))
        ->and($row['subject_id'])->toBeString('INBOX: subject_id is not a string')
        ->and($row['reference'] === null || is_string($row['reference']))->toBeTrue('INBOX: reference is neither a string nor null')
        ->and($row['title'])->toBeString('INBOX: title is not a string')
        ->and((string) $row['title'])->not->toBe('', 'INBOX: the title is empty')
        ->and(data_get($row, 'requester.employee_id'))->toBeString('INBOX: the row has no requester.employee_id')
        ->and(data_get($row, 'requester.name'))->toBeString('INBOX: the row has no requester.name')
        ->and(data_get($row, 'requester.department.id'))->toBeString('INBOX: the row has no requester.department.id')
        ->and(data_get($row, 'requester.department.name'))->toBeString('INBOX: the row has no requester.department.name')
        ->and($row['submitted_at'])->toBeString('INBOX: submitted_at is not a string')
        ->and(data_get($row, 'step.position'))->toBeInt('INBOX: the row has no step.position')
        ->and(data_get($row, 'step.kind'))->toBeString('INBOX: the row has no step.kind')
        ->and(data_get($row, 'step.label'))->toBeString('INBOX: the row has no step.label')
        ->and($row['status'])->toBeString('INBOX: status is not a string');
}

/** Every value under a key named $key, anywhere in $data. */
function isvValuesOfKey(mixed $data, string $key): array
{
    $found = [];

    if (is_array($data)) {
        foreach ($data as $k => $v) {
            if ($k === $key) {
                $found[] = $v;
            }
            array_push($found, ...isvValuesOfKey($v, $key));
        }
    }

    return $found;
}

/** Every key, anywhere in $data. */
function isvKeys(mixed $data): array
{
    $keys = [];

    if (is_array($data)) {
        foreach ($data as $k => $v) {
            if (is_string($k)) {
                $keys[] = $k;
            }
            array_push($keys, ...isvKeys($v));
        }
    }

    return $keys;
}

/** Fails if the row reveals the restricted type (id, code or either name). */
function isvAssertMasked(array $row, LeaveType $type, string $where): void
{
    $body = (string) json_encode($row, JSON_UNESCAPED_UNICODE);
    foreach ([$type->id, '"'.$type->code.'"', $type->name_ar, $type->name_en] as $needle) {
        expect(str_contains($body, (string) $needle))->toBeFalse("H-17: {$where} reveals the restricted leave type ({$needle})");
    }
}

function isvSick(User $u, string $date = '2026-12-07'): string
{
    v29As($u);
    $r = test()->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('sick')->id, 'starts_on' => $date, 'ends_on' => $date]);
    expect($r->status())->toBe(201, 'setup: sick leave submission answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 200));

    return (string) $r->json('data.id');
}

/** The leave_type shape GET leave-requests/{id} shows $u, in $lang. */
function isvDetailType(User $u, string $leaveId, string $lang): array
{
    v29As($u);
    $r = test()->getJson("/api/v1/leave-requests/{$leaveId}", ['Accept-Language' => $lang]);
    expect($r->status())->toBe(200, 'setup: the leave detail answered '.$r->status());

    return (array) $r->json('data.leave_type');
}

/** The value of a dashboard widget for $u (null when the widget is absent). */
function isvWidget(User $u, string $key): mixed
{
    Sanctum::actingAs($u->fresh());
    $r = test()->getJson('/api/v1/dashboard');
    expect($r->status())->toBe(200, 'setup: GET dashboard answered '.$r->status());

    return collect((array) $r->json('data.widgets'))->firstWhere('key', $key)['value'] ?? null;
}

function isvTotal(User $u, array $query = []): int
{
    $r = isvInbox($u, $query);
    expect($r->status())->toBe(200, 'setup: GET approvals/inbox answered '.$r->status());

    return (int) $r->json('meta.total');
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-12-01 09:00:00'); // Tuesday
    $this->w = v29World();
    $this->sick = lvType('sick');
    expect($this->sick->attachment_restricted)->toBeTrue();
});

it('INBOX (1) H-17: the manager\'s row of a sick leave is masked exactly as the leave detail shows it to the manager, in both languages', function () {
    $leave = isvSick($this->w->employee);

    foreach (['en', 'ar'] as $lang) {
        $shown = isvDetailType($this->w->manager, $leave, $lang);
        expect(array_key_exists('id', $shown) && $shown['id'] === null && array_key_exists('code', $shown) && $shown['code'] === null)
            ->toBeTrue('setup: the manager\'s leave detail is not masked: '.json_encode($shown));

        $row = isvRow($this->w->manager, $leave, $lang);
        isvAssertMasked($row, $this->sick, "the manager's inbox row ({$lang})");
        expect($row['request_type'])->toBe('leave')
            ->and(str_contains((string) $row['title'], (string) $shown['name']))->toBeTrue("H-17: the manager's title ({$lang}) does not name the leave as the detail does (\"{$shown['name']}\"): {$row['title']}");
        foreach (isvValuesOfKey($row, 'leave_type') as $type) {
            expect($type)->toEqual($shown, "H-17: a leave_type in the manager's row ({$lang}) differs from the leave detail's masked shape");
        }
    }
});

it('INBOX (1) H-17 guard: HR, who may see the restricted type, reads it in the row (title in the request language)', function () {
    $leave = isvSick($this->w->employee);
    v29Act($this->w->manager, v29Pending($leave)->id)->assertOk();

    foreach (['en' => $this->sick->name_en, 'ar' => $this->sick->name_ar] as $lang => $name) {
        $shown = isvDetailType($this->w->hr, $leave, $lang);
        expect($shown['id'] ?? null)->toBe($this->sick->id, 'setup: HR\'s leave detail is masked');
        $row = isvRow($this->w->hr, $leave, $lang);
        expect(str_contains((string) $row['title'], (string) $name))->toBeTrue("H-17 guard: HR's title ({$lang}) does not name the leave type \"{$name}\": {$row['title']}");
        foreach (isvValuesOfKey($row, 'leave_type') as $type) {
            expect($type)->toEqual($shown, "H-17 guard: a leave_type in HR's row ({$lang}) differs from HR's leave detail");
        }
    }
});

it('INBOX (2) F6: no salary or financial field or value in any row, for the manager or HR', function () {
    foreach ([$this->w->employee, $this->w->manager] as $u) {
        Contract::factory()->permanent()->create(['employee_id' => $u->employee_id])->forceFill(['salary' => ISV_SALARY])->save();
    }
    $ids = [];
    foreach (v29Types() as $type) {
        $ids[$type] = v29Submit($this->w->employee, $type);
    }
    $ids['sick'] = isvSick($this->w->employee, '2026-12-08');

    $check = function (User $viewer, string $who): void {
        foreach (['en', 'ar'] as $lang) {
            $rows = isvRows($viewer, [], $lang);
            expect($rows)->not->toBeEmpty("setup: {$who}'s inbox is empty");
            foreach ($rows as $row) {
                isvAssertSummary($row);
                $body = (string) json_encode($row, JSON_UNESCAPED_UNICODE);
                expect(str_contains($body, '987654'))->toBeFalse("F6: a salary value is in {$who}'s inbox row ({$row['request_type']})");
                $bad = array_values(array_filter(array_unique(isvKeys($row)), fn (string $k): bool => preg_match(ISV_FINANCIAL_KEY, $k) === 1));
                expect($bad)->toBe([], "F6: {$who}'s inbox row ({$row['request_type']}) carries a financial field: ".implode(',', $bad));
            }
        }
    };

    $check($this->w->manager, 'the manager');
    foreach ($ids as $id) {
        v29Act($this->w->manager, v29Pending($id)->id)->assertOk();
    }
    $check($this->w->hr, 'HR');
});

it('INBOX (3): complaints, warnings and evaluations never appear as inbox rows, for anyone', function () {
    $need = v29Submit($this->w->employee, 'administrative_need');
    $complaint = Complaint::factory()->create([
        'complainant_employee_id' => $this->w->employee->employee_id,
        'submitted_by_user_id' => $this->w->employee->id,
        'routing_department_id' => $this->w->it->id,
        'channel' => ComplaintChannel::DepartmentManager,
        'routing_manager_employee_id' => $this->w->manager->employee_id,
    ]);
    $warning = Warning::query()->create([
        'employee_id' => $this->w->employee->employee_id,
        'source' => WarningSource::Hr,
        'created_by_user_id' => $this->w->hr->id,
        'incident_date' => '2026-11-30',
        'description' => 'Repeated lateness',
        'status' => WarningStatus::Recommended,
    ]);
    $evaluation = EmployeeEvaluation::factory()->create([
        'employee_id' => $this->w->employee->employee_id, 'department_id' => $this->w->it->id,
        'evaluator_employee_id' => $this->w->manager->employee_id, 'evaluated_by_administration' => false,
    ]);
    $hidden = [$complaint->id, $warning->id, $evaluation->id];

    expect(isvSubjectIds(isvRows($this->w->manager)))->toBe([$need], 'INBOX (3): the manager\'s inbox is not exactly its pending need');

    foreach (['manager', 'topManager', 'hr', 'admin', 'deputy', 'ceo', 'employee', 'colleague'] as $who) {
        $u = $this->w->{$who};
        foreach (isvRows($u) as $row) {
            expect($row['request_type'] ?? null)->toBeIn(ISV_TYPES, "INBOX (3): {$who}'s inbox has a row of request_type ".json_encode($row['request_type'] ?? null))
                ->and(in_array($row['subject_id'] ?? null, $hidden, true))->toBeFalse("INBOX (3): {$who}'s inbox lists a complaint, warning or evaluation");
        }
        $counts = isvCounts($u); // exactly the five types: no complaint / warning / evaluation counter
        expect(array_sum($counts))->toBe($who === 'manager' ? 1 : 0, "INBOX (3): {$who}'s counts_by_type count something else: ".json_encode($counts));
        foreach (['complaint', 'warning', 'evaluation', 'employee_evaluation'] as $type) {
            foreach (['request_type', 'type'] as $param) {
                $r = isvInbox($u, [$param => $type]);
                expect($r->status() === 422 || ($r->status() === 200 && $r->json('data') === []))->toBeTrue("INBOX (3): ?{$param}={$type} for {$who} answered {$r->status()} with rows");
            }
        }
    }
});

it('INBOX (4): a delegate sees exactly the delegator\'s step rows, masked the same way, and nothing beyond', function () {
    Delegation::factory()->create(['delegator_employee_id' => $this->w->manager->employee_id, 'delegate_employee_id' => $this->w->colleague->employee_id]);
    $sick = isvSick($this->w->employee);
    $need = v29Submit($this->w->employee, 'administrative_need');
    $hrOnly = v29Submit($this->w->opsWorker, 'administrative_need');   // straight to HR (V29 (3))
    $managersOwn = v29Submit($this->w->manager, 'memo');               // straight to HR (V29 (2))

    $managerIds = isvSubjectIds(isvRows($this->w->manager));
    expect($managerIds)->toBe(isvSubjectIds([['subject_id' => $sick], ['subject_id' => $need]]), 'INBOX (4): the delegator\'s inbox is not exactly its two steps');
    expect(isvSubjectIds(isvRows($this->w->colleague)))->toBe($managerIds, 'INBOX (4): the delegate does not see exactly the delegator\'s rows')
        ->and(isvCounts($this->w->colleague))->toBe(isvCounts($this->w->manager), 'INBOX (4): the delegate\'s counts_by_type differ from the delegator\'s');

    foreach (['leave', 'administrative_need', 'memo'] as $type) {
        expect(isvSubjectIds(isvRows($this->w->colleague, ['request_type' => $type])))
            ->toBe(isvSubjectIds(isvRows($this->w->manager, ['request_type' => $type])), "INBOX (4): ?request_type={$type} differs between delegate and delegator");
    }

    foreach (['en', 'ar'] as $lang) {
        $delegateRow = isvRow($this->w->colleague, $sick, $lang);
        $managerRow = isvRow($this->w->manager, $sick, $lang);
        isvAssertMasked($delegateRow, $this->sick, "the delegate's inbox row ({$lang})");
        expect($delegateRow['title'])->toBe($managerRow['title'], "INBOX (4): the delegate's title ({$lang}) differs from the delegator's")
            ->and(isvValuesOfKey($delegateRow, 'leave_type'))->toEqual(isvValuesOfKey($managerRow, 'leave_type'), "INBOX (4): the delegate's leave_type ({$lang}) differs from the delegator's");
    }

    $delegateIds = isvSubjectIds(isvRows($this->w->colleague));
    expect(in_array($hrOnly, $delegateIds, true) || in_array($managersOwn, $delegateIds, true))->toBeFalse('INBOX (4): the delegate sees an HR step');
});

it('INBOX (5): a row reaches only the current approver, whatever ?request_type= / ?type=, paging or a bad type value', function () {
    $ids = [];
    foreach (v29Types() as $key) {
        $ids[isvTypeOf($key)] = v29Submit($this->w->employee, $key);
    }
    $all = array_values($ids);
    sort($all);

    // The current approver: exactly its five rows; each filter (and its alias) isolates one; paging covers them once.
    expect(isvSubjectIds(isvRows($this->w->manager)))->toBe($all, 'setup: the manager does not see the five steps');
    foreach ($ids as $type => $id) {
        foreach (['request_type', 'type'] as $param) {
            $rows = isvRows($this->w->manager, [$param => $type]);
            expect(isvSubjectIds($rows))->toBe([$id], "INBOX (5): ?{$param}={$type} does not isolate the {$type} row")
                ->and($rows[0]['request_type'] ?? null)->toBe($type, "INBOX (5): the {$type} row has request_type ".json_encode($rows[0]['request_type'] ?? null));
        }
    }
    $paged = [];
    foreach (range(1, 6) as $page) {
        $r = isvInbox($this->w->manager, ['per_page' => 1, 'page' => $page]);
        expect($r->status())->toBe(200);
        foreach ((array) $r->json('data') as $row) {
            isvAssertSummary($row);
            $paged[] = $row['subject_id'];
        }
    }
    sort($paged);
    expect($paged)->toBe($all, 'INBOX (5): paging does not list each row exactly once');
    foreach (['request_type', 'type'] as $param) {
        foreach (['bogus', 'complaint', "leave' OR '1'='1", 'LEAVE'] as $bad) {
            $r = isvInbox($this->w->manager, [$param => $bad]);
            expect($r->status() === 422 || ($r->status() === 200 && $r->json('data') === []))->toBeTrue("INBOX (5): ?{$param}={$bad} answered {$r->status()} with ".count((array) $r->json('data')).' rows');
        }
        $r = isvInbox($this->w->manager, [$param => ['leave', 'memo']]);
        expect($r->status() === 422 || ($r->status() === 200 && array_diff(isvSubjectIds((array) $r->json('data')), [$ids['leave'], $ids['memo']]) === []))
            ->toBeTrue("INBOX (5): ?{$param}[]= widened the list");
    }
    $r = isvInbox($this->w->manager, ['request_type' => 'memo', 'type' => 'leave']);
    expect($r->status() === 422 || ($r->status() === 200 && count(array_diff(isvSubjectIds((array) $r->json('data')), [$ids['leave'], $ids['memo']])) === 0 && count((array) $r->json('data')) <= 1))
        ->toBeTrue('INBOX (5): conflicting request_type / type widened the list');

    // Nobody else, by any query: the requester, a colleague, the parent manager, the manager-less worker, HR (its
    // step is not active yet), the CEO and the Deputy. Their counts_by_type are all zero.
    $queries = [[], ['per_page' => 1, 'page' => 2], ['request_type' => 'bogus'], ['type' => 'bogus'], ['request_type' => ['leave']], ['type' => ['leave']],
        ...array_map(fn (string $t): array => ['request_type' => $t], array_keys($ids)),
        ...array_map(fn (string $t): array => ['type' => $t], array_keys($ids))];
    foreach (['employee', 'colleague', 'topManager', 'opsWorker', 'hr', 'admin', 'ceo', 'deputy'] as $who) {
        expect(array_sum(isvCounts($this->w->{$who})))->toBe(0, "INBOX (5): {$who}'s counts_by_type count another approver's steps");
        foreach ($queries as $query) {
            $r = isvInbox($this->w->{$who}, $query);
            expect($r->status())->toBeIn([200, 422], "INBOX (5): {$who} ".http_build_query($query)." answered {$r->status()}");
            $leaked = array_intersect(array_map(fn (array $row): mixed => $row['subject_id'] ?? data_get($row, 'request.subject_id'), (array) $r->json('data')), $all);
            expect($leaked)->toBe([], "INBOX (5): {$who} sees another approver's row with ".http_build_query($query));
        }
    }

    // After the manager decides, the row moves to HR and leaves the manager's inbox.
    v29Act($this->w->manager, v29Pending($ids['leave'])->id)->assertOk();
    expect(in_array($ids['leave'], isvSubjectIds(isvRows($this->w->manager, ['request_type' => 'leave'])), true))->toBeFalse('INBOX (5): the decided step stays in the manager\'s inbox')
        ->and(isvSubjectIds(isvRows($this->w->hr, ['request_type' => 'leave'])))->toBe([$ids['leave']], 'INBOX (5): HR does not get exactly the leave row');
});

it('INBOX (6): counts_by_type covers the whole inbox, equals the filtered totals and the dashboard counters, and never counts a step the viewer can\'t act on', function () {
    $ids = [];
    foreach (v29Types() as $key) {
        $ids[isvTypeOf($key)] = v29Submit($this->w->employee, $key);
    }
    /** counts_by_type == each filtered total, the same on every page, adding up to the list total. */
    $consistent = function (User $u, string $who): array {
        $counts = isvCounts($u);
        foreach ($counts as $type => $n) {
            expect(isvTotal($u, ['request_type' => $type]))->toBe($n, "INBOX (6): {$who}'s counts_by_type.{$type} differs from ?request_type={$type}'s total");
        }
        expect(isvCounts($u, ['per_page' => 1, 'page' => 2]))->toBe($counts, "INBOX (6): {$who}'s counts_by_type depend on the page")
            ->and(array_sum($counts))->toBe(isvTotal($u), "INBOX (6): {$who}'s counts_by_type do not add up to the list total");

        return $counts;
    };
    $five = array_fill_keys(ISV_TYPES, 1);
    $zero = array_fill_keys(ISV_TYPES, 0);
    $sorted = function (array $a): array {
        ksort($a);

        return $a;
    };

    expect($sorted($consistent($this->w->manager, 'the manager')))->toBe($sorted($five), 'INBOX (6): the manager\'s counts_by_type')
        ->and(isvWidget($this->w->manager, 'approvals_waiting'))->toBe(5, 'INBOX (6): the manager\'s approvals_waiting differs from its counts_by_type')
        ->and($sorted($consistent($this->w->hr, 'HR')))->toBe($sorted($zero), 'INBOX (6): HR\'s counts_by_type count the manager\'s steps')
        ->and(isvWidget($this->w->hr, 'hr_approvals_waiting'))->toBe(0, 'INBOX (6): HR\'s counter counts the manager\'s steps')
        ->and($sorted($consistent($this->w->topManager, 'the parent manager')))->toBe($sorted($zero), 'INBOX (6): the parent manager\'s counts_by_type count steps it can\'t act on')
        ->and(isvWidget($this->w->topManager, 'approvals_waiting'))->toBe(0, 'INBOX (6): the parent manager\'s counter counts steps it can\'t act on');

    foreach (['leave', 'memo'] as $type) {
        v29Act($this->w->manager, v29Pending($ids[$type])->id)->assertOk();
    }
    $this->travel(61)->seconds(); // Q-D1: the dashboard is cached up to 60 s per user
    $manager = $consistent($this->w->manager, 'the manager');
    expect($manager['leave'])->toBe(0, 'INBOX (6): the manager still counts its decided leave')
        ->and($manager['memo'])->toBe(0, 'INBOX (6): the manager still counts its decided memo')
        ->and(array_sum($manager))->toBe(3)
        ->and(isvWidget($this->w->manager, 'approvals_waiting'))->toBe(3, 'INBOX (6): the manager\'s counter differs from its counts_by_type after deciding two');

    $hr = $consistent($this->w->hr, 'HR');
    expect($sorted($hr))->toBe($sorted([...$zero, 'leave' => 1, 'memo' => 1]), 'INBOX (6): HR\'s counts_by_type count a step still at the manager')
        ->and(isvTotal($this->w->hr, ['approver_kind' => 'role:hr']))->toBe(2)
        ->and(isvWidget($this->w->hr, 'hr_approvals_waiting'))->toBe(array_sum($hr), 'INBOX (6): HR\'s hr_approvals_waiting differs from its counts_by_type');

    // The requester's own requests are never counted (D3); V44: an HR member's own request is approved at once, so it
    // waits in nobody's inbox, the other HR member's included.
    v29Submit($this->w->hr, 'administrative_need');
    $this->travel(61)->seconds();
    expect($consistent($this->w->hr, 'HR')['administrative_need'])->toBe(0, 'INBOX (6): HR counts its own request')
        ->and(isvWidget($this->w->hr, 'hr_approvals_waiting'))->toBe(2, 'INBOX (6): HR\'s counter counts its own request')
        ->and($consistent($this->w->admin, 'the other HR member')['administrative_need'])->toBe(0, 'INBOX (6) V44: an HR member\'s own request waits for another HR member');
});

it('INBOX (7) V28: the requester, department, step label and title follow Accept-Language', function () {
    $this->w->employee->employee->update(['full_name_ar' => 'سالم الموظف', 'full_name_en' => 'Salem Employee']);
    $this->w->it->update(['name_ar' => 'قسم التقنية', 'name_en' => 'IT Department']);
    $leave = v29Submit($this->w->employee, 'leave'); // unpaid
    $unpaid = lvType('unpaid');
    $arabic = fn (string $s): bool => preg_match('/\p{Arabic}/u', $s) === 1;

    $check = function (User $viewer, string $who) use ($leave, $unpaid, $arabic): void {
        $labels = [];
        foreach ([
            'en' => ['Salem Employee', 'IT Department', $unpaid->name_en, $unpaid->name_ar],
            'ar' => ['سالم الموظف', 'قسم التقنية', $unpaid->name_ar, $unpaid->name_en],
        ] as $lang => [$name, $department, $typeName, $otherName]) {
            $row = isvRow($viewer, $leave, $lang);
            $label = (string) data_get($row, 'step.label');
            $labels[$lang] = $label;
            expect(data_get($row, 'requester.employee_id'))->toBe($this->w->employee->employee_id)
                ->and($row['subject_id'])->toBe($leave)
                ->and(data_get($row, 'requester.name'))->toBe($name, "V28: requester.name is not in {$lang} ({$who})")
                ->and(data_get($row, 'requester.department.id'))->toBe($this->w->it->id)
                ->and(data_get($row, 'requester.department.name'))->toBe($department, "V28: requester.department.name is not in {$lang} ({$who})")
                ->and(str_contains((string) $row['title'], (string) $typeName))->toBeTrue("V28: the title is not in {$lang} ({$who}): {$row['title']}")
                ->and(str_contains((string) $row['title'], (string) $otherName))->toBeFalse("V28: the {$lang} title carries the other language ({$who}): {$row['title']}")
                ->and($arabic($label))->toBe($lang === 'ar', "V28: step.label is not in {$lang} ({$who}): {$label}");
        }
        expect($labels['en'])->not->toBe($labels['ar'], "V28: step.label does not follow Accept-Language ({$who})");
    };

    $check($this->w->manager, 'manager step');
    v29Act($this->w->manager, v29Pending($leave)->id)->assertOk();
    $check($this->w->hr, 'HR step');
});
