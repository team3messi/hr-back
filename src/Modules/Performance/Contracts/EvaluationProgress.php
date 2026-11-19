<?php

declare(strict_types=1);

namespace Modules\Performance\Contracts;

/**
 * Progress of a cycle's evaluation forms, for the department reports, reminders, escalation and the completion
 * rule (M1: a department is complete only when its evaluations AND its report are submitted).
 *
 * A form is DONE when it is submitted, acknowledged or excluded (excluded forms stay in the total and count as done,
 * so a full-month leave never blocks completion). Bound in Performance's registrar.
 */
interface EvaluationProgress
{
    /** Forms of employees evaluated in $departmentId (the department they're in on the month's last day). */
    public function forDepartment(string $cycleId, string $departmentId): EvaluationProgressSnapshot;

    /** Forms assigned to one evaluator (an employee id: the manager who fills them), e.g. for "x remaining" alerts. */
    public function forEvaluator(string $cycleId, string $evaluatorEmployeeId): EvaluationProgressSnapshot;

    /**
     * Forms evaluated by Administration (evaluator_employee_id NULL: top-level managers, or no manager anywhere up
     * the tree). Not any department's duty; listed in Administration's alerts and the day-4 escalation.
     */
    public function forAdministration(string $cycleId): EvaluationProgressSnapshot;

    /**
     * Departments with at least one form in the cycle.
     *
     * @return list<string>
     */
    public function departmentsWithForms(string $cycleId): array;

    /**
     * Evaluators (employee ids) with at least one form in the cycle; a top-level manager's form has no evaluator
     * employee (Administration evaluates it) and is not listed here.
     *
     * @return list<string>
     */
    public function evaluatorsWithForms(string $cycleId): array;
}
