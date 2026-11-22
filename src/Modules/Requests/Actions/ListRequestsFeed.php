<?php

declare(strict_types=1);

namespace Modules\Requests\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveRequest;
use Modules\Requests\Enums\FeedScope;
use Modules\Requests\Enums\FeedType;
use Modules\Workflow\Actions\ListApprovalInbox;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * F2: the unified requests feed, ONE keyset-paginated UNION ALL over the request types (like the request history),
 * newest first. The scope is applied inside every branch BEFORE the filters, which only narrow it:
 *  - mine: the viewer's own requests;
 *  - team: for each type, everyone (that type's view-all permission) or the viewer's managed subtree; never the
 *    viewer's own rows; for the CEO and the Deputy CEO only a subtree they head (M-9: never the company-wide part);
 *  - awaiting_me: requests with a pending step the viewer may decide now (the inbox rule, ListApprovalInbox).
 * Each row of the page then passes its type's own isVisibleTo() (defence in depth) and takes its `abilities` from the
 * type's own resource. A restricted leave type the viewer may not see is masked as "Leave" (H-17). No counts.
 */
final readonly class ListRequestsFeed
{
    /** Roles whose `team` scope is only the subtree they head, never company-wide (M-9, owner decision 2026-11-22). */
    private const array NO_COMPANY_WIDE_ROLES = [Role::Ceo, Role::DeputyCeo];

    public function __construct(private ListApprovalInbox $inbox) {}

    /**
     * @param  array{type: ?FeedType, status: ?string, from: ?CarbonImmutable, to: ?CarbonImmutable, employee_id: ?string}  $filters
     * @return CursorPaginator<int, non-empty-array<string, mixed>>
     */
    public function handle(User $viewer, FeedScope $scope, array $filters, int $perPage, Request $request): CursorPaginator
    {
        $selects = [];

        foreach ($filters['type'] !== null ? [$filters['type']] : FeedType::cases() as $type) {
            $select = $this->source($type, $viewer, $scope);

            if ($select === null) {
                continue;
            }

            $employeeColumn = 't.'.$type->employeeColumn();
            $selects[] = $select
                ->when($filters['employee_id'] !== null, fn (Builder $q) => $q->where($employeeColumn, $filters['employee_id']))
                ->when($filters['status'] !== null, fn (Builder $q) => $q->where('t.status', $filters['status']))
                ->when($filters['from'] !== null, fn (Builder $q) => $q->where('t.created_at', '>=', $filters['from']?->startOfDay()))
                ->when($filters['to'] !== null, fn (Builder $q) => $q->where('t.created_at', '<', $filters['to']?->addDay()->startOfDay()));
        }

        if ($selects === []) {
            return new CursorPaginator([], $perPage, null, ['path' => Paginator::resolveCurrentPath(), 'cursorName' => 'cursor']);
        }

        $union = array_shift($selects);

        foreach ($selects as $select) {
            $union->unionAll($select);
        }

        $page = DB::query()->fromSub($union, 'feed')
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        if (! $page instanceof CursorPaginator) {
            throw new LogicException('cursorPaginate() returns the framework cursor paginator.');
        }

        return $page->setCollection($this->hydrate(collect($page->items()), $viewer, $request));
    }

    /** One branch of the UNION: the type's rows in the viewer's scope (null = none). */
    private function source(FeedType $type, User $viewer, FeedScope $scope): ?Builder
    {
        $employeeId = $viewer->employee_id;

        if ($employeeId === null) {
            return null; // no employee record (system admin): no own requests, no team, no approval steps
        }

        $column = 't.'.$type->employeeColumn();
        $query = DB::table($type->table().' as t')
            ->selectRaw("'{$type->value}' AS type, t.id AS id, t.created_at AS submitted_at");

        return match ($scope) {
            FeedScope::Mine => $query->where($column, $employeeId),
            FeedScope::Team => $this->team($type, $viewer, $query->where($column, '!=', $employeeId)),
            FeedScope::AwaitingMe => $type->hasApprovals() ? $query->where($column, '!=', $employeeId)->whereIn('t.id', $this->awaiting($type, $viewer)) : null,
        };
    }

    private function team(FeedType $type, User $viewer, Builder $query): ?Builder
    {
        // M-9: the CEO and the Deputy CEO never get the company-wide (view-all) part; a department they head counts.
        $companyWide = ! $viewer->hasAnyRole(array_map(fn (Role $role): string => $role->value, self::NO_COMPANY_WIDE_ROLES));

        if ($companyWide && $viewer->can($type->viewAllPermission()->value)) {
            return $query;
        }

        $subtree = $viewer->employee?->managedDepartmentSubtreeIds() ?? [];

        if ($subtree === []) {
            return null;
        }

        // A fault report belongs to the department it was filed in (FaultReport::isVisibleTo); the others to the
        // employee's current department (Employee::isManagerOf).
        return $type === FeedType::FaultReport
            ? $query->whereIn('t.department_id', $subtree)
            : $query->whereIn('t.employee_id', Employee::query()->whereIn('department_id', $subtree)->select('id')->toBase());
    }

    /** The subject ids of $type with a pending step the viewer may decide now. */
    private function awaiting(FeedType $type, User $viewer): Builder
    {
        return ApprovalInstance::query()
            ->where('subject_type', $type->morphAlias())
            ->whereIn('id', $this->inbox->pendingSteps($viewer, null)->select('approval_instance_id')->toBase())
            ->select('subject_id')
            ->toBase();
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return Collection<int, non-empty-array<string, mixed>>
     */
    private function hydrate(Collection $rows, User $viewer, Request $request): Collection
    {
        $byType = $rows->filter(fn (mixed $row): bool => is_object($row))
            ->groupBy(fn (object $row): string => (string) ($row->type ?? ''));
        $models = [];
        $decidable = [];

        foreach ($byType as $value => $group) {
            $type = FeedType::from((string) $value);
            $ids = $group->map(fn (object $row): string => (string) ($row->id ?? ''))->all();
            $models[$type->value] = $type->model()::query()->with($type->relations())->whereIn('id', $ids)->get()->keyBy('id');
            $decidable[$type->value] = $type->hasApprovals()
                ? $this->awaiting($type, $viewer)->whereIn('subject_id', $ids)->pluck('subject_id')->map(fn (mixed $id): string => (string) $id)->all()
                : [];
        }

        return $rows->map(function (mixed $row) use ($models, $decidable, $viewer, $request): ?array {
            $type = is_object($row) ? FeedType::tryFrom((string) ($row->type ?? '')) : null;
            $model = $type === null ? null : ($models[$type->value] ?? collect())->get((string) ($row->id ?? ''));

            if ($type === null || ! $model instanceof Model || ! $this->visible($model, $viewer)) {
                return null;
            }

            return $this->row($type, $model, $viewer, $request, in_array((string) $model->getKey(), $decidable[$type->value] ?? [], true));
        })->filter()->values();
    }

    private function visible(Model $model, User $viewer): bool
    {
        return method_exists($model, 'isVisibleTo') && $model->isVisibleTo($viewer) === true;
    }

    /** @return array<string, mixed> */
    private function row(FeedType $type, Model $model, User $viewer, Request $request, bool $decide): array
    {
        $employee = $model->getRelationValue($type === FeedType::FaultReport ? 'reporter' : 'employee');
        $abilities = $type->resource($model)->resolve($request)['abilities'] ?? [];
        $flag = fn (string $key): bool => is_array($abilities) && ($abilities[$key] ?? false) === true;
        $status = $model->getAttribute('status');
        $submittedAt = $model->getAttribute('created_at');

        return [
            'type' => $type->value,
            'id' => (string) $model->getKey(),
            'employee' => $employee instanceof Employee ? ['id' => $employee->id, 'name' => $employee->translatedName()] : null,
            'status' => $status instanceof \BackedEnum ? $status->value : $status,
            'submitted_at' => $submittedAt instanceof \DateTimeInterface ? CarbonImmutable::instance($submittedAt)->toIso8601String() : null,
            'leave_type' => $model instanceof LeaveRequest ? $this->leaveType($model, $viewer) : null,
            'abilities' => [
                'decide' => $decide,
                'withdraw' => $flag('withdraw'),
                'cancel' => $flag('cancel'),
            ],
        ];
    }

    /** @return array{id: ?string, code: ?string, name: string} */
    private function leaveType(LeaveRequest $leave, User $viewer): array
    {
        $type = $leave->leaveType;
        $visible = $leave->typeVisibleTo($viewer);

        return [
            'id' => $visible ? $type->id : null,
            'code' => $visible ? $type->code : null,
            'name' => $visible ? $type->name : (string) __('leave.generic_type'),
        ];
    }
}
