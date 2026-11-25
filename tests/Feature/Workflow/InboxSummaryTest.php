<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Models\Memo;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Tests\Feature\Workflow\Support\World;

/*
| The approvals inbox gives every row one type-agnostic summary: request_type, reference, title (request language,
| only what the approver may see), requester, submitted_at, current_step and subject. A `type` filter narrows it, the
| total always equals the rows, and a page costs the same number of queries whatever its size.
*/

beforeEach(function () {
    $this->travelTo('2026-11-24 10:00:00');
    $this->w = World::build();
    $this->w->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
    $GLOBALS['isNext'] = 0; // document numbers and dates restart in every test
});

function isSubmit(object $subject, Employee $requester): ApprovalInstance
{
    return World::engine()->submit($subject, World::user($requester));
}

/** One pending request of every type by $requester; returns [type => subject]. */
function isEveryType(Employee $requester, int $n = 1): array
{
    $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
    $made = [];

    foreach (range(1, $n) as $ignored) {
        $i = ++$GLOBALS['isNext'];
        $leave = LeaveRequest::factory()->create(['employee_id' => $requester->id, 'leave_type_id' => $annual->id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-03', 'amount' => 3]);
        $items = ItemRequest::factory()->create(['employee_id' => $requester->id, 'number' => sprintf('IR-2026-%04d', $i)]);
        ItemRequestLine::factory()->count(2)->create(['item_request_id' => $items->id]);
        $need = AdministrativeNeed::factory()->create(['employee_id' => $requester->id, 'title' => "New laptop {$i}"]);
        $correction = FingerprintCorrection::factory()->create(['employee_id' => $requester->id, 'date' => sprintf('2026-11-%02d', 17 + $i)]); // one per day
        $memo = Memo::query()->create([
            'number' => sprintf('MM-2026-%04d', $i), 'employee_id' => $requester->id, 'type' => MemoType::Problem,
            'subject' => "Air conditioner {$i}", 'body' => 'Broken.', 'status' => MemoStatus::Pending,
        ]);

        foreach ([$leave, $items, $need, $correction, $memo] as $subject) {
            isSubmit($subject, $requester);
        }

        $made = ['leave_request' => $leave, 'item_request' => $items, 'administrative_need' => $need, 'fingerprint_correction' => $correction, 'memo' => $memo];
    }

    return $made;
}

/** @return array<string, array<string, mixed>> the manager's inbox rows by subject type */
function isRows(string $query = '', string $language = 'en'): array
{
    return collect((array) test()->withHeader('Accept-Language', $language)->getJson('/api/v1/approvals/inbox'.$query)->assertOk()->json('data'))
        ->keyBy('subject.type')->all();
}

it('summarizes every request type in one shape', function () {
    $subjects = isEveryType($this->w->employee);
    Sanctum::actingAs(World::user($this->w->manager));
    $rows = isRows();

    expect(array_keys($rows))->toEqualCanonicalizing(['leave_request', 'item_request', 'administrative_need', 'fingerprint_correction', 'memo']);

    foreach ($rows as $type => $row) {
        expect($row)->toHaveKeys(['request_type', 'reference', 'title', 'requester', 'submitted_at', 'current_step', 'subject'])
            ->and($row['subject']['id'])->toBe($subjects[$type]->id)
            ->and($row['requester'])->toBe(['employee_id' => $this->w->employee->id, 'id' => $this->w->employee->id, 'name' => 'Sara Ali', 'department' => ['id' => $this->w->it->id, 'name' => $this->w->it->fresh()->name]])
            ->and($row['current_step']['id'])->toBe($row['step']['id'])
            ->and($row['current_step']['approver_kind'])->toBe('department_manager')
            ->and($row['current_step']['label'])->toBeString()->not->toBe('');
    }

    expect($rows['leave_request'])->toMatchArray(['request_type' => 'leave', 'reference' => null, 'title' => 'Annual leave: 3 days, 2026-12-01 → 2026-12-03'])
        ->and($rows['item_request'])->toMatchArray(['request_type' => 'store_item', 'reference' => 'IR-2026-0001', 'title' => '2 items'])
        ->and($rows['administrative_need'])->toMatchArray(['request_type' => 'administrative_need', 'reference' => null, 'title' => 'New laptop 1'])
        ->and($rows['fingerprint_correction'])->toMatchArray(['request_type' => 'fingerprint_correction', 'reference' => null, 'title' => '2026-11-18: punch correction'])
        ->and($rows['memo'])->toMatchArray(['request_type' => 'memo', 'reference' => 'MM-2026-0001', 'title' => 'Air conditioner 1']);
});

it('writes the title and names in the request language', function () {
    isEveryType($this->w->employee);
    Sanctum::actingAs(World::user($this->w->manager));
    $rows = isRows('', 'ar');

    expect($rows['leave_request']['title'])->toBe('إجازة اعتيادية: 3 أيام، من 2026-12-01 إلى 2026-12-03')
        ->and($rows['item_request']['title'])->toBe('2 مواد')
        ->and($rows['fingerprint_correction']['title'])->toBe('2026-11-18: تصحيح بصمة')
        ->and($rows['leave_request']['requester']['name'])->toBe('سارة علي');
});

it('names a restricted (medical) leave type only "Leave" for a manager', function () {
    $sick = LeaveType::query()->where('code', 'sick')->firstOrFail();
    expect($sick->attachment_restricted)->toBeTrue();
    isSubmit(LeaveRequest::factory()->create(['employee_id' => $this->w->employee->id, 'leave_type_id' => $sick->id, 'starts_on' => '2026-11-24', 'ends_on' => '2026-11-24', 'amount' => 1]), $this->w->employee);

    Sanctum::actingAs(World::user($this->w->manager));

    expect(isRows()['leave_request']['title'])->toBe('Leave: 1 day, 2026-11-24 → 2026-11-24');
});

it('filters by one or more request types, and the total always equals the rows', function () {
    isEveryType($this->w->employee);
    Sanctum::actingAs(World::user($this->w->manager));

    $page = fn (string $query): array => $this->getJson('/api/v1/approvals/inbox'.$query)->assertOk()->json();

    foreach (['' => 5, '?type[]=leave' => 1, '?type[]=memo&type[]=store_item' => 2, '?type=memo,store_item,leave' => 3, '?request_type=memo' => 1] as $query => $expected) {
        $body = $page($query);
        expect($body['data'])->toHaveCount($expected, "inbox{$query}")
            ->and($body['meta']['total'])->toBe($expected, "inbox{$query}: the total differs from the rows");
    }

    expect(collect($page('?type[]=memo&type[]=store_item')['data'])->pluck('request_type')->sort()->values()->all())->toBe(['memo', 'store_item']);
    $this->getJson('/api/v1/approvals/inbox?type[]=nothing')->assertUnprocessable();
    $this->getJson('/api/v1/approvals/inbox?type=leave,nothing')->assertUnprocessable();
});

it('loads a page with a constant number of queries, whatever its size', function () {
    // An unmeasured identical request first warms every cache (permissions, settings, labels), so only the inbox's
    // own queries are counted and the result never depends on what else ran before.
    $queries = function (): int {
        $this->getJson('/api/v1/approvals/inbox?per_page=100')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/approvals/inbox?per_page=100')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    isEveryType($this->w->employee, 1);
    Sanctum::actingAs(World::user($this->w->manager));
    $small = $queries();

    isEveryType($this->w->employee, 5); // 25 more rows
    $large = $queries();

    expect($large - $small)->toBeLessThanOrEqual(3, "a 30-row page took {$large} queries, a 5-row page {$small}");
});

it('follows the inbox contract: step_id, subject_id, status, requester.employee_id and the step in the request language', function () {
    $subjects = isEveryType($this->w->employee);
    Sanctum::actingAs(World::user($this->w->manager));

    foreach (['en' => 'label_en', 'ar' => 'label_ar'] as $language => $column) {
        foreach (isRows('', $language) as $type => $row) {
            $step = ApprovalInstanceStep::query()->findOrFail($row['step_id']);
            expect($row)->toMatchArray(['subject_id' => $subjects[$type]->id, 'status' => 'pending'])
                ->and($row['requester']['employee_id'])->toBe($this->w->employee->id)
                ->and($row['step']['position'])->toBe(1)
                ->and($row['step']['kind'])->toBe('department_manager')
                ->and($row['step']['label'])->toBe($step->{$column} ?: $step->label_ar)
                ->and($row['step_id'])->toBe($row['step']['id']);
        }
    }
});

it('counts every type over the whole inbox (without the type filter), equal to each filtered list and to the dashboard', function () {
    isEveryType($this->w->employee, 2);
    Sanctum::actingAs(World::user($this->w->manager));

    $body = $this->getJson('/api/v1/approvals/inbox?request_type=memo&per_page=1')->assertOk()->json();
    $counts = $body['meta']['counts_by_type'];

    expect($body['meta']['total'])->toBe(2) // the filtered total
        ->and($counts)->toBe(['leave' => 2, 'administrative_need' => 2, 'fingerprint_correction' => 2, 'store_item' => 2, 'memo' => 2]);

    foreach ($counts as $type => $count) {
        expect($this->getJson("/api/v1/approvals/inbox?request_type={$type}")->json('meta.total'))->toBe($count, "{$type}: the badge differs from the list");
    }

    $widget = collect((array) $this->getJson('/api/v1/dashboard')->assertOk()->json('data.widgets'))->firstWhere('key', 'approvals_waiting');
    expect($widget['value'] ?? null)->toBe(array_sum($counts));
});

it('shows a row to its assignee only', function () {
    isEveryType($this->w->employee);

    foreach ([$this->w->hr, World::user($this->w->employee), $this->w->ceo, World::user($this->w->topManager)] as $other) {
        Sanctum::actingAs($other);
        expect($this->getJson('/api/v1/approvals/inbox')->assertOk()->json('meta.total'))->toBe(0, "{$other->name} sees another manager's steps");
    }
});

it('end to end: an item request goes from the IT manager\'s inbox to HR\'s at the HR step', function () {
    $request = ItemRequest::factory()->create(['employee_id' => $this->w->employee->id, 'number' => 'IR-2026-0042']);
    ItemRequestLine::factory()->count(3)->create(['item_request_id' => $request->id]);
    isSubmit($request, $this->w->employee);

    Sanctum::actingAs(World::user($this->w->manager));
    $rows = (array) $this->getJson('/api/v1/approvals/inbox')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['request_type' => 'store_item', 'subject_id' => $request->id, 'reference' => 'IR-2026-0042', 'title' => '3 items', 'status' => 'pending'])
        ->and($rows[0]['step']['position'])->toBe(1)
        ->and($rows[0]['step']['kind'])->toBe('department_manager');

    $this->postJson("/api/v1/approval-steps/{$rows[0]['step_id']}/approve")->assertOk();
    expect($this->getJson('/api/v1/approvals/inbox')->json('meta.total'))->toBe(0); // left the manager's inbox

    Sanctum::actingAs($this->w->hr);
    $hrRows = (array) $this->getJson('/api/v1/approvals/inbox')->assertOk()->json('data');
    expect($hrRows)->toHaveCount(1)
        ->and($hrRows[0])->toMatchArray(['subject_id' => $request->id, 'reference' => 'IR-2026-0042', 'title' => '3 items'])
        ->and($hrRows[0]['step']['position'])->toBe(2)
        ->and($hrRows[0]['step']['kind'])->toBe('hr')
        ->and($hrRows[0]['requester']['employee_id'])->toBe($this->w->employee->id);
});
