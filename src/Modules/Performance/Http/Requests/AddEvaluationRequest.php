<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Performance\Services\EvaluationAccess;

final class AddEvaluationRequest extends FormRequest
{
    /** V41: HR (performance.manage) or one of the employee's managers; never oneself. */
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        return $user instanceof User && $employee instanceof Employee
            && app(EvaluationAccess::class)->canAdd($user, $employee);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
        ];
    }
}
