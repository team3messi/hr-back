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
     * `performance.manage` (Administration). Used from the next cycle on (open cycles keep their criteria).
     *
     * @status 201
     */
    public function storeCriterion(SaveCriterionRequest $request, SaveEvaluationCriterion $action): EvaluationCriterionResource
    {
        return new EvaluationCriterionResource($action->handle(null, $request->criterionData()));
    }

    /**
     * Edit an evaluation criterion.
     *
     * `performance.manage`. Rename, reorder or (de)activate; future cycles only.
     */
    public function updateCriterion(SaveCriterionRequest $request, SaveEvaluationCriterion $action): EvaluationCriterionResource
    {
        return new EvaluationCriterionResource($action->handle($request->criterion(), $request->criterionData()));
    }

    /**
     * An employee's year-end summary.
     *
     * The employee, their manager(s) and Admin/HR (others: 404). `data` is null while there is no summary yet.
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
     * `performance.monitor` (Administration, HR, the auditor): completion per department and per evaluator, the grade
     * distribution per evaluator, and the months where an evaluator gave 3+ employees identical grades on every criterion.
     * Never anyone's individual grades.
     *
     * @response array{data: array{year: int, month: int|null, departments: list<array<string, mixed>>, evaluators: list<array<string, mixed>>}}
     */
    public function consistency(MonitorPerformanceRequest $request, ShowConsistencyReport $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($request->integer('year'), $request->filled('month') ? $request->integer('month') : null)]);
    }
}
