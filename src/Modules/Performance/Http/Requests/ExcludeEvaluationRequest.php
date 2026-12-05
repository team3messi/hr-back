<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Performance\Http\Requests\Concerns\ResolvesEvaluation;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;

final class ExcludeEvaluationRequest extends FormRequest
{
    use ResolvesEvaluation;

    public function authorize(): bool
    {
        return $this->allowsOnEvaluation(fn (EvaluationAccess $access, User $user, EmployeeEvaluation $evaluation): bool => $access->isEvaluator($user, $evaluation));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
