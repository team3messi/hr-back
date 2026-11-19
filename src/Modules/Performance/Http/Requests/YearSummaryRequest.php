<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Performance\Actions\ShowEmployeeYearSummary;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Authorized before validation: anyone who may not see the employee's evaluations gets a 404. */
final class YearSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        if (! $user instanceof User || ! $employee instanceof Employee || ! ShowEmployeeYearSummary::allows($user, $employee)) {
            throw new NotFoundHttpException;
        }

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100']];
    }
}
