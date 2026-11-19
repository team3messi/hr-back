<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\DepartmentReports\Models\DepartmentReport;

/** The department's current manager: notes (PATCH), refresh, submit. */
final class UpdateReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $report = $this->route('report');

        return $report instanceof DepartmentReport && Gate::allows('update', $report);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The manager's notes for Administration. */
            'manager_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    public function notes(): ?string
    {
        return $this->filled('manager_notes') ? $this->string('manager_notes')->toString() : null;
    }
}
