<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Enums\Role;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Memos\Models\Memo;
use Modules\Organization\Models\Department;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Enums\RequestHistoryType;
use Modules\Requests\Models\FaultReport;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;

require_once __DIR__.'/needs_helpers.php';

/*
| One request of every type for $w->employee, one day apart (oldest first):
| leave (recorded by HR) · hourly leave · administrative need (approved through the engine) · item request (2 lines,
| on behalf by the manager) · fingerprint correction · memo (pending at the manager) · fault report (resolved).
*/
beforeEach(function (): void {
    $this->travelTo('2026-11-10 09:00:00');
    $this->w = needsWorld();
    $w = $this->w;
    $e = $w->employee->employee;
    $at = fn (int $day): string => sprintf('2026-11-%02d 09:00:00', $day);

    $this->leave = LeaveRequest::factory()->approved()->create([
        'employee_id' => $e->id, 'leave_type_id' => LeaveType::query()->where('code', 'annual')->value('id'),
        'starts_on' => '2026-10-05', 'ends_on' => '2026-10-06', 'amount' => 2, 'reason' => 'سر طبي',
        'recorded_by_hr' => true, 'submitted_by_user_id' => $w->hr->id, 'created_at' => $at(1),
    ]);
    $this->hourly = LeaveRequest::factory()->create([
        'employee_id' => $e->id, 'leave_type_id' => LeaveType::query()->where('code', 'hourly')->value('id'),
        'starts_on' => '2026-10-07', 'ends_on' => '2026-10-07', 'starts_at' => '09:00', 'ends_at' => '10:00', 'amount' => 60,
        'submitted_by_user_id' => $w->employee->id, 'created_at' => $at(2),
    ]);

    $this->travelTo($at(3));
    $this->need = submitNeed($w->employee, ['title' => 'طلب قرطاسية']);
    actingAsUser($w->manager);
    test()->postJson('/api/v1/approval-steps/'.pendingNeedStep($this->need)->id.'/approve')->assertOk();
    actingAsUser($w->admin);
    test()->postJson('/api/v1/approval-steps/'.pendingNeedStep($this->need)->id.'/approve', ['note' => 'تمت الموافقة'])->assertOk();

    $this->item = ItemRequest::factory()->create(['employee_id' => $e->id, 'submitted_by_user_id' => $w->manager->id, 'created_at' => $at(4)]);
    ItemRequestLine::factory()->count(2)->create(['item_request_id' => $this->item->id]);
    $this->fingerprint = FingerprintCorrection::factory()->create(['employee_id' => $e->id, 'date' => '2026-11-04', 'submitted_by_user_id' => $w->employee->id, 'created_at' => $at(5)]);

    $this->travelTo($at(6));
    actingAsUser($w->employee);
    $this->memo = Memo::query()->findOrFail(test()->postJson('/api/v1/memos', ['type' => 'problem', 'subject' => 'تعطل التكييف', 'body' => 'x'])->assertCreated()->json('data.id'));

    $this->fault = FaultReport::factory()->create([
        'reporter_employee_id' => $e->id, 'reported_by_user_id' => $w->employee->id, 'department_id' => $w->it->id, 'item_text' => 'طابعة',
        'status' => FaultStatus::Resolved, 'status_note' => 'تم الإصلاح', 'handled_by_user_id' => $w->admin->id, 'resolved_at' => $at(8), 'created_at' => $at(7),
    ]);
    $this->travelTo('2026-11-10 09:00:00');
    $this->url = "/api/v1/employees/{$e->id}/request-history";
});

const W3_ALL_TYPES = ['fault_report', 'memo', 'fingerprint_correction', 'item_request', 'administrative_need', 'hourly_leave', 'leave'];

it('lists all 7 types newest first, for the employee, their managers and Administration', function (): void {
    foreach ([$this->w->employee, $this->w->manager, $this->w->topManager, $this->w->admin] as $viewer) {
        actingAsUser($viewer);
        expect($this->getJson($this->url)->assertOk()->json('data.*.type'))->toBe(W3_ALL_TYPES);
    }
});

it('returns 404 to anyone else, and for an unknown employee', function (): void {
    $plain = moveUserToDepartment(userWithRoleList(), $this->w->ops);
    $systemAdmin = moveUserToDepartment(userWithRoleList(Role::SystemAdmin), $this->w->ops);
    foreach ([$this->w->colleague, $plain, $systemAdmin] as $viewer) {
        actingAsUser($viewer);
        $this->getJson($this->url)->assertNotFound();
    }
    actingAsUser($this->w->admin);
    $this->getJson('/api/v1/employees/'.fake()->uuid().'/request-history')->assertNotFound();
    actingAsUser($this->w->colleague);
    $this->getJson("{$this->url}?type[]=nope")->assertNotFound(); // authorized before validation
});

it('keeps each type\'s own visibility: HR sees everything (incl. fault reports), managers only fault reports filed in their departments', function (): void {
    actingAsUser($this->w->hr);
    expect($this->getJson($this->url)->assertOk()->json('data.*.type'))->toBe(W3_ALL_TYPES);

    FaultReport::factory()->create(['reporter_employee_id' => $this->w->employee->employee_id, 'department_id' => $this->w->ops->id]);
    actingAsUser($this->w->manager);
    expect(collect($this->getJson($this->url)->json('data'))->where('type', 'fault_report'))->toHaveCount(1);
    actingAsUser($this->w->employee);
    expect(collect($this->getJson($this->url)->json('data'))->where('type', 'fault_report'))->toHaveCount(2);
});

it('describes each row: status, pending step, submitter, decision, outcome, link; never reasons', function (): void {
    actingAsUser($this->w->manager);
    $rows = collect($this->getJson($this->url)->assertOk()->json('data'))->keyBy('type');

    expect($rows['memo'])->toMatchArray(['number' => $this->memo->number, 'title' => 'تعطل التكييف', 'status' => 'pending', 'decision' => null, 'path' => "/requests/memo/{$this->memo->id}"])
        ->and($rows['memo']['awaiting'])->not->toBeNull()
        ->and($rows['administrative_need']['decision'])->toMatchArray(['result' => 'approved', 'note' => 'تمت الموافقة'])
        ->and($rows['administrative_need']['decision']['decided_by']['id'])->toBe($this->w->admin->id)
        ->and($rows['administrative_need']['awaiting'])->toBeNull()
        ->and($rows['item_request']['title'])->toBe('2 items')
        ->and($rows['item_request']['submitted_by']['id'])->toBe($this->w->manager->id)
        ->and($rows['item_request']['path'])->toBe("/store/requests/{$this->item->id}")
        ->and($rows['leave']['decision'])->toMatchArray(['result' => 'recorded'])
        ->and($rows['leave']['period'])->toMatchArray(['starts_on' => '2026-10-05', 'ends_on' => '2026-10-06'])
        ->and($rows['leave'])->not->toHaveKey('reason')
        ->and(json_encode($rows->all()))->not->toContain('سر طبي')
        ->and($rows['hourly_leave']['period'])->toMatchArray(['starts_at' => '09:00', 'ends_at' => '10:00'])
        ->and($rows['fingerprint_correction']['period']['starts_on'])->toBe('2026-11-04')
        ->and($rows['fault_report']['outcome'])->toMatchArray(['note' => 'تم الإصلاح'])
        ->and($rows['fault_report']['path'])->toBe("/fault-reports/{$this->fault->id}");
});

it('filters by type, status and dates', function (): void {
    actingAsUser($this->w->admin);
    expect($this->getJson("{$this->url}?type[]=memo&type[]=leave")->json('data.*.type'))->toBe(['memo', 'leave'])
        ->and($this->getJson("{$this->url}?status=pending")->json('data.*.type'))->toBe(['memo', 'fingerprint_correction', 'item_request', 'hourly_leave'])
        ->and($this->getJson("{$this->url}?from=2026-11-03&to=2026-11-05")->json('data.*.type'))->toBe(['fingerprint_correction', 'item_request', 'administrative_need']);
    $this->getJson("{$this->url}?from=2026-11-05&to=2026-11-03")->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson("{$this->url}?type[]=nope")->assertUnprocessable();
});

it('pages with a cursor without gaps or duplicates', function (): void {
    actingAsUser($this->w->admin);
    $seen = [];
    $url = "{$this->url}?per_page=3";

    while ($url !== null) {
        $page = $this->getJson($url)->assertOk();
        $seen = [...$seen, ...$page->json('data.*.type')];
        $next = $page->json('meta.next_cursor');
        $url = $next === null ? null : "{$this->url}?per_page=3&cursor={$next}";
    }

    expect($seen)->toBe(W3_ALL_TYPES);
});

it('runs a fixed number of queries whatever the number of rows', function (): void {
    actingAsUser($this->w->admin);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($this->url)->assertOk();

        return count(DB::getQueryLog());
    };
    $count(); // warm the permission cache
    $before = $count();

    $e = $this->w->employee->employee;
    ItemRequest::factory()->count(3)->create(['employee_id' => $e->id])->each(fn (ItemRequest $r) => ItemRequestLine::factory()->create(['item_request_id' => $r->id]));
    FingerprintCorrection::factory()->count(3)->sequence(fn ($s) => ['date' => '2026-10-1'.$s->index])->create(['employee_id' => $e->id, 'submitted_by_user_id' => $this->w->colleague->id]);
    LeaveRequest::factory()->count(3)->sequence(fn ($s) => ['starts_on' => '2026-09-1'.$s->index, 'ends_on' => '2026-09-1'.$s->index])->create([
        'employee_id' => $e->id, 'leave_type_id' => LeaveType::query()->where('code', 'annual')->value('id'), 'status' => LeaveRequestStatus::Rejected,
    ]);

    expect($count())->toBe($before);
});

it('shows org-wide viewers only the types of the permissions they hold', function (): void {
    $storekeeper = moveUserToDepartment(userWithRoleList(Role::Storekeeper), $this->w->ops); // store.view_all
    $ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $this->w->ops); // attendance.view_all

    actingAsUser($storekeeper);
    expect($this->getJson($this->url)->assertOk()->json('data.*.type'))->toBe(['item_request']);
    actingAsUser($ceo);
    expect($this->getJson($this->url)->assertOk()->json('data.*.type'))->toBe(['fingerprint_correction'])
        ->and($this->getJson("{$this->url}?type[]=memo")->assertOk()->json('data'))->toBe([]);
});

it('keeps a terminated (soft-deleted) employee\'s history for org-wide viewers only', function (): void {
    $this->w->employee->employee->delete();

    actingAsUser($this->w->admin);
    expect($this->getJson($this->url)->assertOk()->json('data.*.type'))->toBe(W3_ALL_TYPES);
    actingAsUser($this->w->colleague);
    $this->getJson($this->url)->assertNotFound();
});

it('follows the CURRENT manager after a transfer', function (): void {
    $sales = Department::factory()->create();
    $salesManager = managerUserOf($sales);
    $this->w->employee->employee->update(['department_id' => $sales->id]);

    actingAsUser($salesManager); // everything except the fault report filed in IT
    expect($this->getJson($this->url)->assertOk()->json('data.*.type'))->toBe(array_values(array_diff(W3_ALL_TYPES, ['fault_report'])));
    actingAsUser($this->w->manager);
    $this->getJson($this->url)->assertNotFound();
});

it('shows a rejection and its note to the manager, as the request\'s own timeline does', function (): void {
    $need = submitNeed($this->w->employee, ['title' => 'شاشة']);
    actingAsUser($this->w->manager);
    $this->postJson('/api/v1/approval-steps/'.pendingNeedStep($need)->id.'/reject', ['reason' => 'غير ضروري'])->assertOk();
    $own = $this->getJson("/api/v1/administrative-needs/{$need->id}")->assertOk()->json('data.approval.steps.0.note');

    $row = collect($this->getJson($this->url)->assertOk()->json('data'))->firstWhere('id', $need->id);
    expect($row['status'])->toBe('rejected')
        ->and($row['decision'])->toMatchArray(['result' => 'rejected', 'note' => 'غير ضروري'])
        ->and($row['decision']['note'])->toBe($own);
});

it('never lists complaints', function (): void {
    expect(array_column(RequestHistoryType::cases(), 'value'))->not->toContain('complaint');
    actingAsUser($this->w->admin);
    $this->getJson("{$this->url}?type[]=complaint")->assertUnprocessable();
});

it('pages ties on submitted_at by id across types, and caps per_page at 100', function (): void {
    $e = $this->w->employee->employee;
    $tie = '2026-11-09 12:00:00';
    $ids = [
        ItemRequest::factory()->create(['employee_id' => $e->id, 'created_at' => $tie])->id,
        FingerprintCorrection::factory()->create(['employee_id' => $e->id, 'date' => '2026-11-08', 'created_at' => $tie])->id,
        FaultReport::factory()->create(['reporter_employee_id' => $e->id, 'created_at' => $tie])->id,
        LeaveRequest::factory()->create(['employee_id' => $e->id, 'leave_type_id' => LeaveType::query()->where('code', 'annual')->value('id'), 'starts_on' => '2026-08-03', 'ends_on' => '2026-08-03', 'created_at' => $tie])->id,
    ];
    rsort($ids);

    actingAsUser($this->w->admin);
    $seen = [];
    $url = "{$this->url}?per_page=2";
    while ($url !== null) {
        $page = $this->getJson($url)->assertOk();
        $seen = [...$seen, ...$page->json('data.*.id')];
        $next = $page->json('meta.next_cursor');
        $url = $next === null ? null : "{$this->url}?per_page=2&cursor={$next}";
    }

    expect(array_slice($seen, 0, 4))->toBe($ids) // newest (the tie) first, ordered by id desc
        ->and($seen)->toHaveCount(11)->and(array_unique($seen))->toHaveCount(11)
        ->and($this->getJson("{$this->url}?per_page=100")->assertOk()->json('data'))->toHaveCount(11);
    $this->getJson("{$this->url}?per_page=101")->assertUnprocessable();
    expect(CarbonImmutable::parse($this->getJson($this->url)->json('data.0.submitted_at'))->toDateTimeString())->toBe($tie);
});
