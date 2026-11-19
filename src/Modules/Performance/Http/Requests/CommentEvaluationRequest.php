<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Performance\Http\Requests\Concerns\ResolvesEvaluation;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;

final class CommentEvaluationRequest extends FormRequest
{
    use ResolvesEvaluation;

    public function authorize(): bool
    {
        return $this->allowsOnEvaluation(fn (EvaluationAccess $access, User $user, EmployeeEvaluation $evaluation): bool => $access->isOwn($user, $evaluation));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** One comment or objection, within 5 working days of the submission. */
            'comment' => ['required', 'string', 'max:5000'],
            /** true = an objection (HR is notified); grades never change automatically. */
            'is_objection' => ['sometimes', 'boolean'],
        ];
    }
}
