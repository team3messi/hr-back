<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\AdjustBalance;
use Modules\Leave\Actions\BalanceHistory;
use Modules\Leave\Actions\ListEmployeeBalances;
use Modules\Leave\Actions\ListTeamBalances;
use Modules\Leave\Actions\RecordOpeningBalance;
use Modules\Leave\Http\Requests\AdjustBalanceRequest;
use Modules\Leave\Http\Requests\BalanceHistoryRequest;
use Modules\Leave\Http\Requests\BalancesRequest;
use Modules\Leave\Http\Requests\OpeningBalanceRequest;
use Modules\Leave\Http\Requests\TeamBalancesRequest;
use Modules\Leave\Http\Resources\BalanceResource;
use Modules\Leave\Http\Resources\LedgerEntryResource;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\Balance;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Leave: balances
 */
final class BalanceController
{
    /**
     * An employee's leave balances.
     *
     * The employee, their department manager (subtree) or `leave.view_all`. One row per active type with a
     * balance, at `date` (default today; a future date includes the accrual earned by then). Pending
     * requests are `reserved` and already deducted from `available` (R13). Restricted (medical) types are left
     * out for everyone but the employee and `leave.view_all` (H-17).
     */
    public function index(BalancesRequest $request, Employee $employee, ListEmployeeBalances $action): AnonymousResourceCollection
    {
        return BalanceResource::collection($action->handle($employee, $request->atDate(), $this->user($request)));
    }

    /**
     * Balance history of one type and year.
     *
     * Same access as the balances. Ledger entries (`type` = ledger: opening, accrual, grant, carry_over,
     * carry_over_forfeit, adjustment, correction_refund) merged with one `consumed` line per request that
     * has active days that year (negative amount). Newest first. A restricted (medical) type answers 404 to
     * everyone but the employee and `leave.view_all` (H-17).
     *
     * Laravel's page shape: `data` + `current_page`, `per_page`, `total`, `last_page`, `from`, `to`, the page URLs and `links`.
     *
     * @response array{data: list<array{type: 'ledger'|'consumed', id: string, kind: string, date: string, amount: float, created_at: string|null, month?: int|null, reason?: string|null, leave_request_id?: string|null, created_by_user_id?: string|null, ends_on?: string, status?: string}>, current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null, path: string, first_page_url: string, last_page_url: string, next_page_url: string|null, prev_page_url: string|null, links: list<array{url: string|null, label: string, active: bool}>}
     */
    public function history(BalanceHistoryRequest $request, Employee $employee, BalanceHistory $action): JsonResponse
    {
        $type = LeaveType::query()->findOrFail($request->string('leave_type_id')->toString());

        abort_unless($type->visibleTo($this->user($request), $employee->id), 404);

        return response()->json($action->handle(
            $employee,
            $type,
            $request->year(),
            $request->perPage(),
            max(1, $request->integer('page', 1)),
        )->toArray());
    }

    /**
     * Record an opening balance.
     *
     * Requires `leave_balances.manage` (hr). The balance at go-live (D9), once per type and year; later
     * corrections are adjustments. Only accrual (annual) and grant (sick) types. Credits and leave dated on
     * or before it are folded into it; accrual continues after its month. Audited as `balance_adjusted`.
     */
    public function opening(OpeningBalanceRequest $request, Employee $employee, RecordOpeningBalance $action): LedgerEntryResource
    {
        /** @status 201 */
        return new LedgerEntryResource($action->handle(
            $employee,
            LeaveType::query()->findOrFail($request->string('leave_type_id')->toString()),
            $request->float('amount'),
            $request->effectiveOn(),
            $this->user($request)->id,
        ));
    }

    /**
     * Adjust a balance.
     *
     * Requires `leave_balances.manage` (hr). Signed amount (2 decimals) with a required reason; audited as
     * `balance_adjusted` and shown in the history. A negative adjustment cannot take the balance below 0.
     */
    public function adjust(AdjustBalanceRequest $request, Employee $employee, AdjustBalance $action): LedgerEntryResource
    {
        /** @status 201 */
        return new LedgerEntryResource($action->handle(
            $employee,
            LeaveType::query()->findOrFail($request->string('leave_type_id')->toString()),
            $request->float('amount'),
            $request->string('reason')->toString(),
            $request->effectiveOn(),
            $this->user($request)->id,
        ));
    }

    /**
     * Team leave balances.
     *
     * `leave.view_all` (everyone) or a department manager (their subtree, without themselves), D4. Active
     * employees ordered by employee number, each with their balances at `date` (default today).
     *
     * Laravel's page shape: `data` + `current_page`, `per_page`, `total`, `last_page`, `from`, `to`, the page URLs and `links`.
     *
     * @response array{data: list<array{employee: array{id: string, employee_number: string, name: string, department: array{id: string, name: string}}, balances: list<BalanceResource>}>, current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null, path: string, first_page_url: string, last_page_url: string, next_page_url: string|null, prev_page_url: string|null, links: list<array{url: string|null, label: string, active: bool}>}
     */
    public function team(TeamBalancesRequest $request, ListTeamBalances $action): JsonResponse
    {
        $page = $action->handle($this->user($request), $request->departmentId(), $request->atDate(), $request->perPage(), $request->employmentType());

        return response()->json($page->through(fn (array $row): array => [
            'employee' => [
                'id' => $row['employee']->id,
                'employee_number' => $row['employee']->employee_number,
                'name' => $row['employee']->translatedName(),
                'department' => [
                    'id' => $row['employee']->department->id,
                    'name' => $row['employee']->department->name,
                ],
            ],
            'balances' => array_map(fn (Balance $b): array => (new BalanceResource($b))->toArray($request), $row['balances']),
        ])->toArray());
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
