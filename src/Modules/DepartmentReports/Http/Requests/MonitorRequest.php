<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\DepartmentReports\Policies\DepartmentReportPolicy;

/** performance.monitor (administration, hr, auditor). */
final class MonitorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(DepartmentReportPolicy::MONITOR);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
