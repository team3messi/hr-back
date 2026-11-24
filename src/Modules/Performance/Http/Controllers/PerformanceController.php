<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Performance\Actions\ListEvaluationCriteria;
use Modules\Performance\Actions\SaveEvaluationCriterion;
use Modules\Performance\Actions\ShowConsistencyReport;
use Modules\Performance\Actions\ShowEmployeeYearSummary;
use Modules\Performance\Http\Requests\ListCriteriaRequest;
use Modules\Performance\Http\Requests\MonitorPerformanceRequest;
use Modules\Performance\Http\Requests\SaveCriterionRequest;
use Modules\Performance\Http\Requests\YearSummaryRequest;
use Modules\Performance\Http\Resources\EvaluationCriterionResource;
use Modules\Performance\Http\Resources\YearSummaryResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @tags Evaluations: criteria and reports
 */
final class PerformanceController extends Controller
{
    /**
     * List evaluation criteria.
     *
     * Any logged-in user. Active ones by default (`include_inactive=1` for all), in order.
     */
    public function criteria(ListCriteriaRequest $request, ListEvaluationCriteria $action): AnonymousResourceCollection
    {
        return EvaluationCriterionResource::collection($action->handle($request->boolean('include_inactive')));
    }

    /**
     * Create an evaluation criterion.
     *
     * `performance.manage` (HR). Used from the next cycle on (open cycles keep their criteria).
     *
     * @status 201
     */
    public function storeCriterion(SaveCriterionRequest $request, SaveEvaluationCriterion $action): EvaluationCriterionResource
    {
        /** @status 201 */
        return new EvaluationCriterionResource($action->handle(null, $request->criterionData()));
    }

    /**
     * Edit an evaluation criterion.
     *
     * `performance.manage`. Rename, reorder or (de)activate; future cycles only.
     *
     * @throws NotFoundHttpException
     */
    public function updateCriterion(SaveCriterionRequest $request, SaveEvaluationCriterion $action): EvaluationCriterionResource
    {
        return new EvaluationCriterionResource($action->handle($request->criterion(), $request->criterionData()));
    }

    /**
     * An employee's year-end summary.
     *
     * The employee, their manager(s) and Admin/HR (others: 404). `data` is null while there is no summary yet.
     *
     * @response array{data: YearSummaryResource|null}
     */
    public function yearSummary(YearSummaryRequest $request, Employee $employee, ShowEmployeeYearSummary $action): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $summary = $action->handle($employee, $request->integer('year'), $user);

        return response()->json(['data' => $summary === null ? null : (new YearSummaryResource($summary))->resolve($request)]);
    }

    /**
     * Consistency report.
     *
     * `performance.monitor` (HR and the Deputy CEO): completion per department and per evaluator, and per evaluator a
     * flag when they gave 3+ employees identical grades on every criterion in a month (G-13 / H-07: no grade
     * distribution, no month list). Never anyone's individual grades.
     *
     * @response array{data: array{year: int, month: int|null, departments: list<array{department: array{id: string, name: string|null}, forms: int, done: int, completion_rate: float}>, evaluators: list<array{evaluator: array{type: 'administration'|'manager', id: string|null, name: string|null}, forms: int, done: int, completion_rate: float, uniform_grades: bool}>}}
     */
    public function consistency(MonitorPerformanceRequest $request, ShowConsistencyReport $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($request->integer('year'), $request->filled('month') ? $request->integer('month') : null)]);
    }
}
