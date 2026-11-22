<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

final class StoreContractRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        $employee = $this->route('employee');
        $user = $this->user();

        // H-04: never one's own contract (another HR member, or the CEO / Deputy when none exists).
        return $employee instanceof Employee && $user instanceof User && OwnRecordGuard::mayActOn($user, $employee, Permission::ContractsManage);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Contract type = employment type (S3). */
            'type' => ['required', Rule::enum(EmploymentType::class)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            /** Required for fixed_term and trainee; optional (open-ended) for permanent and part_time. Must be >= starts_on. */
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'notes' => ['nullable', 'string', 'max:2000'],
            /** F6: salary in IQD, up to 2 decimals (numeric(12,2)); null = not recorded. */
            'salary' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            /** Optional signed contract: PDF, JPG or PNG, max 10 MB. Send as multipart/form-data. */
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }
}
