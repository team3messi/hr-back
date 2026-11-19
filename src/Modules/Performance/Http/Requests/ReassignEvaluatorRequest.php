<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Performance\Http\Requests\Concerns\ResolvesEvaluation;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;

final class ReassignEvaluatorRequest extends FormRequest
{
    use ResolvesEvaluation;

    public function authorize(): bool
    {
        return $this->allowsOnEvaluation(fn (EvaluationAccess $access, User $user, EmployeeEvaluation $evaluation): bool => $access->canManage($user, $evaluation));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** The new evaluator: an active employee other than the evaluated one. */
            'evaluator_employee_id' => ['required', 'uuid', 'exists:employees,id'],
        ];
    }
}
