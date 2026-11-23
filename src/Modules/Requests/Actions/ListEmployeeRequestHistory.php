<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveType;
use Modules\Requests\Data\RequestHistoryRow;
use Modules\Requests\Enums\RequestHistoryType;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * One employee's request history (§1 employee file): leave, hourly leave, administrative needs, item requests,
 * fingerprint corrections, memos and fault reports, newest first, as ONE keyset-paginated UNION ALL. Never complaints.
 *
 * Row visibility follows each type's own rules: the employee sees all of their own; their current managers see every
 * type, fault reports only when filed in a department they manage; an org-wide viewer sees a type only with that
 * type's view-all permission (leave.view_all, requests.view_all, store.view_all, attendance.view_all, memos.view_all,
 * fault_reports.manage). Only metadata is listed: no reasons (medical), descriptions, attachments or money.
 * Decisions, current step labels, names, leave types and item counts are loaded per page in a fixed number of queries.
 */
final class ListEmployeeRequestHistory
{
    /** Every branch of the UNION selects these columns in this order. */
    private const string LEAVE = "CASE WHEN lt.unit = 'minutes' THEN 'hourly_leave' ELSE 'leave' END AS type, t.id AS id, NULL AS number, NULL AS title, t.status AS status, t.created_at AS submitted_at, t.submitted_by_user_id AS submitted_by_user_id, t.leave_type_id AS ref_id, t.starts_on AS starts_on, t.ends_on AS ends_on, t.starts_at AS starts_at, t.ends_at AS ends_at, NULL AS outcome_note, NULL::timestamp AS outcome_at, NULL::uuid AS outcome_by_user_id, t.recorded_by_hr AS recorded";

    private const string NEED = "'administrative_need' AS type, t.id AS id, NULL AS number, t.title AS title, t.status AS status, t.created_at AS submitted_at, t.submitted_by_user_id AS submitted_by_user_id, NULL::uuid AS ref_id, NULL::date AS starts_on, NULL::date AS ends_on, NULL::time AS starts_at, NULL::time AS ends_at, t.completion_note AS outcome_note, t.completed_at AS outcome_at, t.completed_by_user_id AS outcome_by_user_id, false AS recorded";

    private const string ITEM = "'item_request' AS type, t.id AS id, NULL AS number, NULL AS title, t.status AS status, t.created_at AS submitted_at, t.submitted_by_user_id AS submitted_by_user_id, t.for_department_id AS ref_id, NULL::date AS starts_on, NULL::date AS ends_on, NULL::time AS starts_at, NULL::time AS ends_at, t.close_note AS outcome_note, NULL::timestamp AS outcome_at, NULL::uuid AS outcome_by_user_id, false AS recorded";

    private const string FINGERPRINT = "'fingerprint_correction' AS type, t.id AS id, NULL AS number, NULL AS title, t.status AS status, t.created_at AS submitted_at, t.submitted_by_user_id AS submitted_by_user_id, NULL::uuid AS ref_id, t.date AS starts_on, t.date AS ends_on, t.requested_in AS starts_at, t.requested_out AS ends_at, NULL AS outcome_note, NULL::timestamp AS outcome_at, NULL::uuid AS outcome_by_user_id, false AS recorded";

    private const string MEMO = "'memo' AS type, t.id AS id, t.number AS number, t.subject AS title, t.status AS status, t.created_at AS submitted_at, t.submitted_by_user_id AS submitted_by_user_id, t.leave_type_id AS ref_id, t.starts_on AS starts_on, t.ends_on AS ends_on, t.starts_at AS starts_at, t.ends_at AS ends_at, NULL AS outcome_note, NULL::timestamp AS outcome_at, NULL::uuid AS outcome_by_user_id, false AS recorded";

    private const string FAULT = "'fault_report' AS type, t.id AS id, NULL AS number, t.item_text AS title, t.status AS status, t.created_at AS submitted_at, t.reported_by_user_id AS submitted_by_user_id, NULL::uuid AS ref_id, NULL::date AS starts_on, NULL::date AS ends_on, NULL::time AS starts_at, NULL::time AS ends_at, t.status_note AS outcome_note, t.resolved_at AS outcome_at, t.handled_by_user_id AS outcome_by_user_id, false AS recorded";

    /**
     * @param  list<RequestHistoryType>  $types  empty = all
     * @return CursorPaginator<int, array<string, mixed>>
     */
    public function handle(Employee $employee, User $viewer, array $types, ?string $status, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): CursorPaginator
    {
        $types = $types === [] ? RequestHistoryType::cases() : $types;
        $selects = [];

        foreach ($this->sources($employee, $viewer, $types) as $select) {
            $selects[] = $select
                ->when($status !== null, fn (Builder $q) => $q->where('t.status', $status))
                ->when($from !== null, fn (Builder $q) => $q->where('t.created_at', '>=', $from?->startOfDay()))
                ->when($to !== null, fn (Builder $q) => $q->where('t.created_at', '<', $to?->addDay()->startOfDay()));
        }

        if ($selects === []) {
            return new CursorPaginator([], $perPage, null, ['path' => Paginator::resolveCurrentPath(), 'cursorName' => 'cursor']);
        }

        $union = array_shift($selects);

        foreach ($selects as $select) {
            $union->unionAll($select);
        }

        $page = DB::query()->fromSub($union, 'history')
            ->whereIn('type', array_map(fn (RequestHistoryType $t): string => $t->value, $types))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        if (! $page instanceof CursorPaginator) {
            throw new LogicException('cursorPaginate() returns the framework cursor paginator.');
        }

        $rows = collect($page->items())->map(fn (object $row): RequestHistoryRow => RequestHistoryRow::fromDatabase($row))->values();

        return $page->setCollection($this->hydrate($rows, $employee, $viewer));
    }

    /**
     * @param  list<RequestHistoryType>  $types
     * @return list<Builder>
     */
    private function sources(Employee $employee, User $viewer, array $types): array
    {
        $self = $viewer->employee_id === $employee->id;
        $manager = ! $self && ($viewer->employee?->isManagerOf($employee) ?? false);
        $allowed = fn (Permission $permission): bool => $self || $manager || $viewer->can($permission->value);
        $wants = fn (RequestHistoryType ...$wanted): bool => array_filter($wanted, fn (RequestHistoryType $w): bool => in_array($w, $types, true)) !== [];
        $sources = [];

        if ($wants(RequestHistoryType::Leave, RequestHistoryType::HourlyLeave) && $allowed(Permission::LeaveViewAll)) {
            $sources[] = DB::table('leave_requests as t')->join('leave_types as lt', 'lt.id', '=', 't.leave_type_id')
                ->where('t.employee_id', $employee->id)->selectRaw(self::LEAVE);
        }

        if ($wants(RequestHistoryType::AdministrativeNeed) && $allowed(Permission::RequestsViewAll)) {
            $sources[] = DB::table('administrative_needs as t')->where('t.employee_id', $employee->id)->selectRaw(self::NEED);
        }

        if ($wants(RequestHistoryType::ItemRequest) && $allowed(Permission::StoreViewAll)) {
            $sources[] = DB::table('item_requests as t')->where('t.employee_id', $employee->id)->selectRaw(self::ITEM);
        }

        if ($wants(RequestHistoryType::FingerprintCorrection) && $allowed(Permission::AttendanceViewAll)) {
            $sources[] = DB::table('fingerprint_corrections as t')->where('t.employee_id', $employee->id)->selectRaw(self::FINGERPRINT);
        }

        if ($wants(RequestHistoryType::Memo) && $allowed(Permission::MemosViewAll)) {
            $sources[] = DB::table('memos as t')->where('t.employee_id', $employee->id)->selectRaw(self::MEMO);
        }

        // Fault reports (FaultReport::isVisibleTo): the reporter, fault_reports.manage, or the managers of the
        // department the report was filed in (not requests.view_all).
        $faultsManager = $viewer->can(Permission::FaultReportsManage->value);

        if ($wants(RequestHistoryType::FaultReport) && ($self || $faultsManager || $viewer->employee !== null)) {
            $sources[] = DB::table('fault_reports as t')->where('t.reporter_employee_id', $employee->id)
                ->when(! $self && ! $faultsManager, fn (Builder $q) => $q->whereIn('t.department_id', $viewer->employee?->managedDepartmentSubtreeIds() ?? []))
                ->selectRaw(self::FAULT);
        }

        return $sources;
    }

    /**
     * @param  Collection<int, RequestHistoryRow>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function hydrate(Collection $rows, Employee $employee, User $viewer): Collection
    {
        $instances = $rows->isEmpty() ? collect() : ApprovalInstance::query()
            ->with('steps')
            ->where(function ($q) use ($rows): void {
                foreach ($rows->groupBy(fn (RequestHistoryRow $r): string => $r->type->morphAlias()) as $alias => $group) {
                    $q->orWhere(fn ($w) => $w->where('subject_type', $alias)->whereIn('subject_id', $group->map(fn (RequestHistoryRow $r): string => $r->id)->all()));
                }
            })
            ->get()
            ->keyBy(fn (ApprovalInstance $i): string => $i->subject_type.':'.$i->subject_id);

        $userIds = $rows->flatMap(fn (RequestHistoryRow $r): array => [$r->submittedByUserId, $r->outcomeByUserId])
            ->merge($instances->flatMap(fn (ApprovalInstance $i): array => [$i->cancelled_by_user_id, ...$i->steps->map(fn (ApprovalInstanceStep $s): ?string => $s->decided_by_user_id)->all()]))
            ->filter()->unique()->values()->all();
        $users = User::query()->with('employee')->whereIn('id', $userIds)->get()->keyBy('id');

        $leaveTypeIds = $rows->filter(fn (RequestHistoryRow $r): bool => in_array($r->type, [RequestHistoryType::Leave, RequestHistoryType::HourlyLeave, RequestHistoryType::Memo], true))
            ->map(fn (RequestHistoryRow $r): ?string => $r->refId)->filter()->unique()->values()->all();
        $leaveTypes = LeaveType::query()->whereIn('id', $leaveTypeIds)->get()->keyBy('id');

        $itemIds = $rows->filter(fn (RequestHistoryRow $r): bool => $r->type === RequestHistoryType::ItemRequest)->map(fn (RequestHistoryRow $r): string => $r->id)->values()->all();
        $itemCounts = $itemIds === [] ? collect() : DB::table('item_request_lines')->whereIn('item_request_id', $itemIds)
            ->groupBy('item_request_id')->selectRaw('item_request_id, count(*) AS line_count')->pluck('line_count', 'item_request_id');

        $person = function (?string $userId) use ($users): ?array {
            $user = $userId === null ? null : $users->get($userId);

            return $user instanceof User ? ['id' => $user->id, 'name' => $user->employee?->translatedName() ?? $user->name] : null;
        };

        return $rows->map(function (RequestHistoryRow $row) use ($instances, $leaveTypes, $itemCounts, $person, $employee, $viewer): array {
            $leaveType = $row->refId === null ? null : $leaveTypes->get($row->refId);
            // H-17 / P-B09: a restricted (medical) type reads "leave" for everyone but the employee and HR, who also
            // see no note but their own.
            $masked = $leaveType instanceof LeaveType && ! $leaveType->visibleTo($viewer, $employee->id);

            return $this->entry(
                $row,
                $instances->get($row->type->morphAlias().':'.$row->id),
                $leaveType,
                (int) $itemCounts->get($row->id, 0),
                $person,
                $masked ? $viewer->id : null,
            );
        })->values();
    }

    /**
     * @param  callable(?string): (array{id: string, name: string}|null)  $person
     * @return array<string, mixed>
     */
    private function entry(RequestHistoryRow $row, ?ApprovalInstance $instance, ?LeaveType $leaveType, int $lines, callable $person, ?string $maskedFor): array
    {
        $type = $row->type;
        $typeName = $maskedFor === null ? $leaveType?->name : __('leave.generic_type');

        $title = match ($type) {
            RequestHistoryType::Leave, RequestHistoryType::HourlyLeave => $typeName,
            RequestHistoryType::ItemRequest => trans_choice('requests.history.item_request_title', $lines, ['count' => $lines]),
            RequestHistoryType::FingerprintCorrection => __('requests.history.fingerprint_title', ['date' => $row->startsOn]),
            default => $row->title,
        };

        $hasPeriod = in_array($type, [RequestHistoryType::Leave, RequestHistoryType::HourlyLeave, RequestHistoryType::Memo, RequestHistoryType::FingerprintCorrection], true);
        $submittedAt = CarbonImmutable::parse($row->submittedAt)->toIso8601String();
        $recorded = $row->recorded ? ['result' => 'recorded', 'note' => null, 'decided_at' => $submittedAt, 'decided_by' => $person($row->submittedByUserId)] : null;

        return [
            'type' => $type->value,
            'id' => $row->id,
            'number' => $row->number,
            'title' => is_string($title) ? $title : null,
            // B3-2: the one shape (LeaveType::shapeFor), masked for viewers who may not see a restricted type; null on
            // rows without a leave type (like the requests feed).
            'leave_type' => $leaveType?->shapeFor($maskedFor === null),
            'period' => $hasPeriod && $row->startsOn !== null ? [
                'starts_on' => $row->startsOn,
                'ends_on' => $row->endsOn,
                'starts_at' => $row->startsAt === null ? null : substr($row->startsAt, 0, 5),
                'ends_at' => $row->endsAt === null ? null : substr($row->endsAt, 0, 5),
            ] : null,
            'status' => $row->status,
            'awaiting' => $instance?->currentStep()?->translatedLabel(),
            'submitted_at' => $submittedAt,
            'submitted_by' => $person($row->submittedByUserId),
            'decision' => $this->decision($instance, $person, $maskedFor) ?? $recorded,
            'outcome' => $row->outcomeNote === null && $row->outcomeAt === null ? null : [
                'note' => $row->outcomeNote,
                'at' => $row->outcomeAt === null ? null : CarbonImmutable::parse($row->outcomeAt)->toIso8601String(),
                'by' => $person($row->outcomeByUserId),
            ],
            'path' => $type->path($row->id),
        ];
    }

    /**
     * The engine's final decision: the deciding step (approved / rejected) or the cancellation; null while pending.
     * $maskedFor (a viewer of a restricted leave, P-B09): only that user's own note is shown.
     *
     * @param  callable(?string): (array{id: string, name: string}|null)  $person
     * @return array<string, mixed>|null
     */
    private function decision(?ApprovalInstance $instance, callable $person, ?string $maskedFor): ?array
    {
        if (! $instance instanceof ApprovalInstance || $instance->status === InstanceStatus::Pending) {
            return null;
        }

        if ($instance->status === InstanceStatus::Cancelled) {
            return ['result' => 'cancelled', 'note' => $maskedFor === null ? $instance->cancel_reason : null, 'decided_at' => $instance->finished_at?->toIso8601String(), 'decided_by' => $person($instance->cancelled_by_user_id)];
        }

        $wanted = $instance->status === InstanceStatus::Rejected ? StepStatus::Rejected : StepStatus::Approved;
        $step = $instance->steps->filter(fn (ApprovalInstanceStep $s): bool => $s->status === $wanted)->sortByDesc('position')->first();

        return [
            'result' => $wanted->value,
            'note' => $maskedFor === null || $step?->decided_by_user_id === $maskedFor ? $step?->note : null,
            'decided_at' => ($step->decided_at ?? $instance->finished_at)?->toIso8601String(),
            'decided_by' => $person($step?->decided_by_user_id),
        ];
    }
}
