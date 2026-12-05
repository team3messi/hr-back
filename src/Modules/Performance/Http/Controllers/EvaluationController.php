<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Performance\Actions\AcknowledgeEvaluation;
use Modules\Performance\Actions\AddEvaluation;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Actions\ExcludeEvaluation;
use Modules\Performance\Actions\ListEvaluations;
use Modules\Performance\Actions\ReassignEvaluator;
use Modules\Performance\Actions\ReopenEvaluation;
use Modules\Performance\Actions\RespondToEvaluation;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\ShowEvaluation;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Enums\PeriodType;
use Modules\Performance\Http\Requests\AcknowledgeEvaluationRequest;
use Modules\Performance\Http\Requests\AddEvaluationRequest;
use Modules\Performance\Http\Requests\CommentEvaluationRequest;
use Modules\Performance\Http\Requests\ExcludeEvaluationRequest;
use Modules\Performance\Http\Requests\ListEvaluationsRequest;
use Modules\Performance\Http\Requests\ReassignEvaluatorRequest;
use Modules\Performance\Http\Requests\ReopenEvaluationRequest;
use Modules\Performance\Http\Requests\RespondEvaluationRequest;
use Modules\Performance\Http\Requests\SaveScoresRequest;
use Modules\Performance\Http\Requests\SubmitEvaluationRequest;
use Modules\Performance\Http\Resources\EvaluationResource;
use Modules\Performance\Models\EmployeeEvaluation;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Monthly employee evaluations. Visible ONLY to the employee (once submitted), their manager(s) and
 * Admin/HR; anything else is a 404. Every action authorizes before validating.
 *
 * @tags Evaluations
 */
final class EvaluationController extends Controller
{
    /**
     * List evaluations.
     *
     * `scope=mine` (my own), `to_evaluate` (the forms I fill), `all` (everything I may see, default). Filters: cycle,
     * department, employee, status, year, month. Newest month first.
     */
    public function index(ListEvaluationsRequest $request, ListEvaluations $action): AnonymousResourceCollection
    {
        return EvaluationResource::collection($action->handle($this->user($request), $request->scope(), $request->filters(), $request->perPage()));
    }

    /**
     * Show an evaluation.
     *
     * With the cycle's criteria and grades (word + number), the month's attendance (live while a draft, frozen at
     * submission), the employee's comment / objection and HR's response.
     *
     * @throws NotFoundHttpException
     */
    public function show(Request $request, string $evaluation, ShowEvaluation $action): EvaluationResource
    {
        return new EvaluationResource($action->handle($evaluation, $this->user($request)));
    }

    /**
     * Add an evaluation.
     *
     * V41: HR (`performance.manage`) or one of the employee's managers adds the employee's form for a month (this month
     * or earlier) without waiting for the monthly opening. Added by a manager: that manager evaluates it; by HR: the
     * usual evaluator, or Administration when there is none. Then it is filled and submitted as usual. One form per
     * employee per month (422); never for the CEO / Deputy CEO, oneself (403), a future month or a final year (422).
     *
     * @status 201
     */
    public function store(AddEvaluationRequest $request, Employee $employee, AddEvaluation $action): JsonResponse
    {
        $monthly = $request->periodType() === PeriodType::Monthly;
        $evaluation = $action->handle(
            $this->user($request),
            $employee,
            $monthly ? $request->integer('year') : null,
            $monthly ? $request->integer('month') : null,
            $request->periodType(),
            $monthly ? null : $request->string('starts_on')->toString(),
            $request->periodType() === PeriodType::Custom ? $request->string('ends_on')->toString() : null,
        );

        return $this->detail($evaluation, $request)->response()->setStatusCode(201);
    }

    /**
     * Save grades.
     *
     * The evaluator (HR, i.e. Administration & HR, for a top-level manager), while a draft. Partial saves are allowed.
     *
     * @throws NotFoundHttpException
     */
    public function scores(SaveScoresRequest $request, SaveEvaluationScores $action): EvaluationResource
    {
        $grades = [];

        foreach ($request->array('scores') as $score) {
            if (is_array($score) && is_string($score['criterion_id'] ?? null) && is_numeric($score['grade'] ?? null)) {
                $grades[$score['criterion_id']] = Grade::from((int) $score['grade']);
            }
        }

        return $this->detail($action->handle($request->evaluation(), $this->user($request), $grades), $request);
    }

    /**
     * Submit an evaluation.
     *
     * Every criterion must be graded. Locks it and freezes the month's attendance; the employee is notified.
     *
     * @throws NotFoundHttpException
     */
    public function submit(SubmitEvaluationRequest $request, SubmitEvaluation $action): EvaluationResource
    {
        return $this->detail($action->handle($request->evaluation(), $this->user($request)), $request);
    }

    /**
     * Exclude from evaluation.
     *
     * The evaluator leaves a draft out with a reason (e.g. a full-month leave). It counts as done and is left out of
     * the year-end summary.
     *
     * @throws NotFoundHttpException
     */
    public function exclude(ExcludeEvaluationRequest $request, ExcludeEvaluation $action): EvaluationResource
    {
        return $this->detail($action->handle($request->evaluation(), $this->user($request), $request->string('reason')->toString()), $request);
    }

    /**
     * Reopen an evaluation.
     *
     * HR (`performance.manage`), with a reason, until the employee acknowledges it. Audited.
     *
     * @throws NotFoundHttpException
     */
    public function reopen(ReopenEvaluationRequest $request, ReopenEvaluation $action): EvaluationResource
    {
        return $this->detail($action->handle($request->evaluation(), $this->user($request), $request->string('reason')->toString()), $request);
    }

    /**
     * Reassign the evaluator.
     *
     * HR (`performance.manage`), on a draft (e.g. the manager is absent). Audited.
     */
    public function reassign(ReassignEvaluatorRequest $request, ReassignEvaluator $action): EvaluationResource
    {
        $evaluator = Employee::query()->findOrFail($request->string('evaluator_employee_id')->toString());

        return $this->detail($action->handle($request->evaluation(), $this->user($request), $evaluator), $request);
    }

    /**
     * Acknowledge my evaluation.
     *
     * The employee confirms they have seen it (never automatic). It can't be reopened afterwards.
     *
     * @throws NotFoundHttpException
     */
    public function acknowledge(AcknowledgeEvaluationRequest $request, AcknowledgeEvaluation $action): EvaluationResource
    {
        return $this->detail($action->handle($request->evaluation(), $this->user($request)), $request);
    }

    /**
     * Comment on / object to my evaluation.
     *
     * Once, within the comment window (setting `performance_comment_window_working_days`, default 5 working days) of the submission. An objection notifies HR; grades never change automatically.
     *
     * @throws NotFoundHttpException
     */
    public function comment(CommentEvaluationRequest $request, CommentOnEvaluation $action): EvaluationResource
    {
        return $this->detail($action->handle($request->evaluation(), $this->user($request), $request->string('comment')->toString(), $request->boolean('is_objection')), $request);
    }

    /**
     * Respond to a comment / objection.
     *
     * HR (`evaluations.respond`), once. Visible to the employee, the manager and Admin/HR.
     *
     * @throws NotFoundHttpException
     */
    public function respond(RespondEvaluationRequest $request, RespondToEvaluation $action): EvaluationResource
    {
        return $this->detail($action->handle($request->evaluation(), $this->user($request), $request->string('response')->toString()), $request);
    }

    private function detail(EmployeeEvaluation $evaluation, Request $request): EvaluationResource
    {
        return new EvaluationResource(app(ShowEvaluation::class)->handle($evaluation->id, $this->user($request)));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
