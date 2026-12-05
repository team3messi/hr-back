<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Http\Requests\ChooseYearEndRequest;
use Modules\Leave\Http\Requests\DecidePayoutRequest;
use Modules\Leave\Http\Requests\ListPayoutsRequest;
use Modules\Leave\Http\Resources\YearEndChoiceResource;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Policies\LeaveBalancePolicy;
use Modules\Leave\Services\YearEndChoices;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Leave year end (V53)
 */
final class YearEndController
{
    /**
     * The employee's year-end choices.
     *
     * Whoever may see the employee's balances. One row per annual leave type for the current year (chosen or
     * not, with the expected remaining days and whether the December window is open), plus the previous year's
     * payout rows with their HR status.
     *
     * @response array{data: list<array{year: int, leave_type: array{id: string, name: string}, choice: YearEndChoiceResource|null, remaining: float|null, opens_on: string, closes_on: string, can_choose: bool}>}
     */
    public function index(Request $request, Employee $employee, YearEndChoices $action): JsonResponse
    {
        abort_unless(Gate::allows(LeaveBalancePolicy::VIEW, [$employee]), 403);
        $user = $this->user($request);
        $canChoose = Gate::allows(LeaveBalancePolicy::CHOOSE_YEAR_END, [$employee]);

        return response()->json(['data' => array_map(fn (array $row): array => [
            'year' => $row['year'],
            'leave_type' => ['id' => $row['leave_type']->id, 'name' => $row['leave_type']->name],
            'choice' => $row['choice'] === null ? null : (new YearEndChoiceResource($row['choice']->setRelation('leaveType', $row['leave_type'])))->toArray($request),
            /** Expected remaining days at 31 December (current year only). */
            'remaining' => $row['remaining'],
            'opens_on' => $row['opens_on'],
            'closes_on' => $row['closes_on'],
            /** The December window is open and the viewer is the employee. */
            'can_choose' => $row['open'] && $canChoose && $user->employee_id === $employee->id,
        ], $action->forEmployee($employee, CarbonImmutable::today()))]);
    }

    /**
     * Choose what happens to the remaining days at year end.
     *
     * The employee themself, in December of the current year (until 31 December; may change it). All of the
     * remaining days are carried over or paid out. 403 for anyone else; 422 outside December or for a type
     * that is not closed at year end.
     */
    public function choose(ChooseYearEndRequest $request, Employee $employee, LeaveType $leaveType, YearEndChoices $action): JsonResponse
    {
        // 200 whether the choice is new or changed.
        return (new YearEndChoiceResource($action->choose($employee, $leaveType, $request->choice(), $this->user($request), CarbonImmutable::today())))
            ->response()
            ->setStatusCode(200);
    }

    /**
     * Year-end payouts (HR).
     *
     * Requires `leave_balances.manage`. Pending first. Filters: `status`, `year`.
     */
    public function payouts(ListPayoutsRequest $request, YearEndChoices $action): AnonymousResourceCollection
    {
        return YearEndChoiceResource::collection($action->payouts($request->status(), $request->year(), $request->perPage()));
    }

    /**
     * Approve a year-end payout.
     *
     * `leave_balances.manage`, never one's own (403). The days stay deducted from the closed year; the money is
     * paid outside the system. 422 when not pending.
     */
    public function approve(DecidePayoutRequest $request, LeaveYearEndChoice $payout, YearEndChoices $action): YearEndChoiceResource
    {
        return new YearEndChoiceResource($action->decide($payout, true, $request->note(), $this->user($request)));
    }

    /**
     * Reject a year-end payout.
     *
     * As approve, with a required `note`. The days are carried over to the next year instead.
     */
    public function reject(DecidePayoutRequest $request, LeaveYearEndChoice $payout, YearEndChoices $action): YearEndChoiceResource
    {
        return new YearEndChoiceResource($action->decide($payout, false, $request->note(), $this->user($request)));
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
