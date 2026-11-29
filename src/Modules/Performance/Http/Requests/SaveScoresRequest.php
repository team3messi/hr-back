<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Performance\Http\Requests\Concerns\ResolvesEvaluation;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;

final class SaveScoresRequest extends FormRequest
{
    use ResolvesEvaluation;

    public function authorize(): bool
    {
        return $this->allowsOnEvaluation(fn (EvaluationAccess $access, User $user, EmployeeEvaluation $evaluation): bool => $access->canEvaluate($user, $evaluation));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** One grade per criterion of the cycle: 1 (weak) … 10 (excellent). Partial saves are allowed while a draft. */
            'scores' => ['required', 'array', 'min:1', 'max:20'],
            'scores.*.criterion_id' => ['required', 'uuid', 'distinct'],
            'scores.*.grade' => ['required', 'integer', 'between:1,10'],
        ];
    }
}
