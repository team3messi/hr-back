<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\EmployeeEvaluationScore;
use Modules\Performance\Services\EvaluationAbilities;

/**
 * An evaluation as seen by someone allowed (EvaluationAccess): the employee, their manager(s) or Admin/HR. Grades are
 * shown as the word + number; the month's attendance next to it (frozen once submitted).
 *
 * @property array{evaluation: EmployeeEvaluation, attendance: array<string, int|string>|null}|EmployeeEvaluation $resource
 */
final class EvaluationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        [$evaluation, $attendance, $detail] = is_array($this->resource)
            ? [$this->resource['evaluation'], $this->resource['attendance'], true]
            : [$this->resource, null, false];

        $cycle = $evaluation->cycle;
        $data = [
            'id' => $evaluation->id,
            /**
             * The month's cycle: `deadline_on` is the last working day to submit the forms (Y-m-d); `escalation_on` the
             * day after, when an incomplete department is escalated.
             *
             * @var array{id: string, year: int, month: int, deadline_on: string, escalation_on: string}
             */
            'cycle' => [
                'id' => $cycle->id, 'year' => $cycle->year, 'month' => $cycle->month,
                'deadline_on' => $cycle->deadline_on->toDateString(), 'escalation_on' => $cycle->escalation_on->toDateString(),
            ],
            /**
             * V55: what the form covers. Monthly forms have no dates (the cycle's month).
             *
             * @var array{type: 'monthly'|'weekly'|'custom', starts_on: string|null, ends_on: string|null}
             */
            'period' => [
                'type' => $evaluation->period_type->value,
                'starts_on' => $evaluation->period_start?->toDateString(),
                'ends_on' => $evaluation->period_end?->toDateString(),
            ],
            'employee' => ['id' => $evaluation->employee->id, 'employee_number' => $evaluation->employee->employee_number, 'name' => $evaluation->employee->translatedName()],
            'department' => ['id' => $evaluation->department->id, 'name' => $evaluation->department->name],
            /** Null = evaluated by Administration (top-level manager). */
            'evaluator' => $evaluation->evaluator === null ? null : ['id' => $evaluation->evaluator->id, 'name' => $evaluation->evaluator->translatedName()],
            /**
             * True when Administration evaluates (the employee's head is at the top of the tree).
             *
             * @var bool
             */
            'evaluated_by_administration' => $evaluation->evaluated_by_administration,
            /** draft | submitted | acknowledged | excluded */
            'status' => $evaluation->status,
            'submitted_at' => $evaluation->submitted_at?->toIso8601String(),
            'acknowledged_at' => $evaluation->acknowledged_at?->toIso8601String(),
            'has_comment' => $evaluation->commented_at !== null,
            /** @var bool */
            'is_objection' => $evaluation->is_objection,
            /**
             * V42: the mean of the form's grades (1 … 10, two decimals), once submitted or acknowledged; null for a draft
             * or an excluded form. The employee's star rating is the mean of these.
             */
            'average' => self::average($evaluation),
            /**
             * F3: what this viewer may do on it now (UX only; every endpoint still checks). Same on the list row.
             *
             * @var array{scores: bool, submit: bool, exclude: bool, reopen: bool, reassign: bool, acknowledge: bool, comment: bool, hr_response: bool}
             */
            'abilities' => $this->abilities($request, $evaluation),
        ];

        if (! $detail) {
            return $data;
        }

        $names = collect($cycle->criteria_snapshot ?? [])->keyBy('id');

        return [
            ...$data,
            'exclusion_reason' => $evaluation->status === EvaluationStatus::Excluded ? $evaluation->exclusion_reason : null,
            /** The cycle's criteria (frozen when the forms opened) with the grade given, if any. */
            'scores' => self::scores($evaluation, $names->values()->all()),
            /**
             * The month's attendance: live while a draft, frozen at submission.
             *
             * @var array<string, int|string>|null
             */
            'attendance' => $attendance,
            /** @var string|null */
            'employee_comment' => $evaluation->employee_comment,
            'commented_at' => $evaluation->commented_at?->toIso8601String(),
            /** @var string|null */
            'hr_response' => $evaluation->hr_response,
            'hr_responded_at' => $evaluation->hr_responded_at?->toIso8601String(),
            'reopened_at' => $evaluation->reopened_at?->toIso8601String(),
            /** @var string|null */
            'reopen_reason' => $evaluation->reopen_reason,
            /**
             * EARLIER comments / objections and HR responses, from before a reopen (oldest first); shown labelled as
             * earlier, to the same viewers as the evaluation.
             *
             * @var list<array{comment: string|null, is_objection: bool, commented_at: string|null, hr_response: string|null, hr_responded_at: string|null, reopened_at: string}>
             */
            'comment_history' => array_map(fn (array $entry): array => [
                'comment' => $entry['comment'],
                'is_objection' => $entry['is_objection'],
                'commented_at' => $entry['commented_at'],
                'hr_response' => $entry['hr_response'],
                'hr_responded_at' => $entry['hr_responded_at'],
                'reopened_at' => $entry['reopened_at'],
            ], $evaluation->comment_history ?? []),
        ];
    }

    /** @return array{scores: bool, submit: bool, exclude: bool, reopen: bool, reassign: bool, acknowledge: bool, comment: bool, hr_response: bool} */
    private function abilities(Request $request, EmployeeEvaluation $evaluation): array
    {
        $viewer = $request->user();
        $flags = $viewer instanceof User ? app(EvaluationAbilities::class)->for($viewer, $evaluation) : null;

        return $flags ?? array_fill_keys(['scores', 'submit', 'exclude', 'reopen', 'reassign', 'acknowledge', 'comment', 'hr_response'], false);
    }

    /** V42: mean of the grades of a submitted / acknowledged form. */
    private static function average(EmployeeEvaluation $evaluation): ?float
    {
        if (! in_array($evaluation->status, [EvaluationStatus::Submitted, EvaluationStatus::Acknowledged], true)) {
            return null;
        }

        $grades = $evaluation->scores->map(fn (EmployeeEvaluationScore $s): int => $s->grade->value);

        return $grades->isEmpty() ? null : round((float) $grades->avg(), 2);
    }

    /**
     * The criteria with the grade given (a foreach body, so the OpenAPI document gets the item shape).
     *
     * @param  array<int, array{id: string, code: string, name_ar: string, name_en: string|null, position: int}>  $criteria  the cycle's frozen criteria
     * @return list<array{criterion_id: string, code: string, name: string, grade: int|null, grade_label: string|null}>
     */
    private static function scores(EmployeeEvaluation $evaluation, array $criteria): array
    {
        $rows = [];

        foreach ($criteria as $criterion) {
            $score = $evaluation->scores->first(fn (EmployeeEvaluationScore $s): bool => $s->criterion_id === $criterion['id']);

            $rows[] = [
                'criterion_id' => $criterion['id'],
                'code' => $criterion['code'],
                /** In the request language. */
                'name' => app()->getLocale() === 'en' && $criterion['name_en'] !== null && $criterion['name_en'] !== '' ? $criterion['name_en'] : $criterion['name_ar'],
                /**
                 * 1 (weak) … 10 (excellent), null = not graded yet.
                 *
                 * @var int|null
                 */
                'grade' => $score?->grade->value,
                /** @var string|null */
                'grade_label' => $score?->grade->label(),
            ];
        }

        return $rows;
    }
}
